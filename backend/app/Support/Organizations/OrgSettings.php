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
            'app_name' => 'Proyectos',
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

        return $values;
    }
}
