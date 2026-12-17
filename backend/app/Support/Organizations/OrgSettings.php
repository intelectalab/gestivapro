<?php

namespace App\Support\Organizations;

use App\Models\OrgSetting;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\OrgContext;

/**
 * Ajustes de la organización actual, agrupados por clave. Lo que la organización no guardó
 * sale de los valores de fábrica. Cada cambio queda en la bitácora con el antes y el después.
 */
class OrgSettings
{
    public const DEFAULTS = [
        'general' => [
            'app_name' => 'GestivaPro',
            'public_url' => null,
            'timezone' => 'America/Lima',
        ],
        'access' => [
            'min_length' => 12,
            'expire_days' => 0,
            'max_attempts' => 5,
            'lock_minutes' => 15,
            'email_code' => 'on_failure', // off | always | on_failure
            'mfa' => 'admins', // optional | admins | all
        ],
        'mail' => [
            'mode' => 'platform', // platform | smtp | log
            'host' => null,
            'port' => 587,
            'encryption' => 'tls', // tls | ssl | none
            'username' => null,
            'password_encrypted' => null,
            'from_address' => null,
            'from_name' => null,
        ],
        'modules' => [
            'security' => true,
            'delivery' => true,
            'audits' => true,
            'ai' => false,
            'billing' => true,
        ],
        'labels' => [],
        // S10 · Política de licencias: estado por grupo (permitida | revisar | prohibida).
        'licenses' => ['permisivas' => 'permitida', 'debiles' => 'revisar', 'fuertes' => 'prohibida', 'red' => 'prohibida', 'sin' => 'revisar', 'otras' => 'revisar'],
        // S7b · Recordatorios de fábrica (cada persona apaga los suyos en sus avisos).
        'reminders' => [
            'summary' => 'diario', // diario | semanal | off
            'due_days' => 1, // 0 = apagado
            'sla_days' => 3,
        ],
        // S5 · «Seguridad y entrega»: plazos de corrección (días), cómo se calcula la prioridad, bloqueo y avisos.
        'delivery' => [
            'sla_critica' => 7,
            'sla_alta' => 30,
            'sla_media' => 90,
            'sla_baja' => 180,
            'cvss_critical' => 9.0, // en activos de criticidad alta o crítica
            'cvss_high' => 7.0,
            'epss_high' => 10, // %
            'block_from' => 'alta', // critica | alta | media
            'warn_days' => 3,
            'require_threat_model' => false, // llega en S13
            'scan_timeout' => 30,
            'snippet_days' => 365, // S25 (SEC-20): días que se guarda el fragmento de un hallazgo cerrado
            // D-CARTA-2: pedir la carta de autorización antes de revisar sitios, API y servidores. null = según el modo de
            // la plataforma (interno: no; comercial: sí). La verificación del dominio o del servidor se pide siempre.
            'require_letter' => null,
        ],
        // S12-5: asistente con IA, apagado de fábrica; la organización pone su propia clave.
        'ai' => [
            'enabled' => false,
            'provider' => null, // anthropic | openai | google | compatible
            'model' => null,
            'base_url' => null, // solo «compatible»
            'api_key_encrypted' => null,
            'daily_limit' => 200,
        ],
        // S30 (SUP-01): tope mensual de tokens de IA de toda la organización (asistente, supervisor y pruebas).
        // S37 (D-37-8): precio aproximado en dólares por millón de tokens (0 = no mostrar dólares en las estimaciones).
        'ai_budget' => ['monthly_tokens' => 1500000, 'usd_per_million' => 0],
        // S48 (AYU-03, DT-23): quiénes responden las consultas a una persona (vacío = los administradores).
        'help' => ['responders' => []],
        // S49 (IAJ-02): hora de Lima en que corren de fábrica las evaluaciones programadas (evaluacion_horario).
        'ai_schedule' => ['time' => '02:00'],
        // S49 (CAR-02, RN-237): días sin commits para avisar que un proyecto activo se detuvo (inactividad_dias).
        'portfolio' => ['inactive_days' => 7],
        // S34 (RN-203): puntos de caída del porcentaje de casos superados que crean un hallazgo de regresión de IA.
        'ai_appsec' => ['regression_threshold' => 5],
        // S50 (COR-01, RN-234): límites de una corrección con IA (correccion_max_archivos y correccion_max_lineas).
        'ai_fix' => ['max_files' => 5, 'max_lines' => 200],
        // S11-3, S11-4: dictamen y vigencia de los informes de auditoría.
        'audits' => [
            'pass' => 80,
            'observe' => 60,
            'validity_months' => 12,
        ],
    ];

    /** Módulos que se pueden apagar, con el nombre que ve la gente. */
    public const MODULES = [
        'security' => 'Seguridad (activos, escaneos y hallazgos)',
        'delivery' => 'Entregas y Estándar mínimo',
        'audits' => 'Auditorías',
        'ai' => 'Asistente con IA',
        'billing' => 'Plan y pagos',
    ];

    public function __construct(private readonly OrgContext $context, private readonly AuditLogger $audit) {}

    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        $stored = OrgSetting::where('key', $key)->value('value') ?? [];
        $defaults = self::DEFAULTS[$key] ?? [];

        return $key === 'labels' ? $stored : array_merge($defaults, array_intersect_key($stored, $defaults ?: $stored));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function put(string $key, array $values, string $summary): array
    {
        $before = $this->get($key);
        $after = $key === 'labels' ? $values : array_merge($before, $values);

        if ($before === $after) {
            return $after;
        }

        $setting = OrgSetting::firstOrNew(['key' => $key]);
        $setting->value = $after;
        $setting->updated_by = auth()->id();
        $setting->save();

        $this->audit->record('settings.'.$key, $summary, null, $this->redact($before), $this->redact($after));

        return $after;
    }

    /** Las claves cifradas no se copian a la bitácora. */
    private function redact(array $values): array
    {
        if (array_key_exists('password_encrypted', $values)) {
            $values['password_encrypted'] = $values['password_encrypted'] ? '(guardada)' : null;
        }
        if (array_key_exists('api_key_encrypted', $values)) {
            $values['api_key_encrypted'] = $values['api_key_encrypted'] ? '(guardada)' : null;
        }

        return $values;
    }
}
