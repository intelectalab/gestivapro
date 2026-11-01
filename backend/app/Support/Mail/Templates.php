<?php

namespace App\Support\Mail;

use App\Models\EmailTemplate;
use App\Models\Membership;
use App\Support\Tenancy\OrgContext;

/**
 * Plantillas de correo de la organización (S7b-4). Asunto y texto editables, con variables entre llaves
 * ({nombre}, {organizacion}, {enlace}…); texto simple, sin HTML (cada línea es un párrafo).
 * En los correos de seguridad el código o el enlace lo agrega siempre el sistema, aunque se borre la variable.
 */
class Templates
{
    /** clave => [nombre, asunto, texto, variables, ¿de seguridad?] */
    public const DEFAULTS = [
        'invitacion' => ['Invitación', 'Te invitaron a {organizacion}', "Hola:\n{invita} te invitó a {organizacion} como {rol}.\nEl enlace vale 72 horas y sirve una sola vez.", ['organizacion', 'invita', 'rol', 'enlace'], true],
        'recuperar' => ['Recuperar contraseña', 'Recupera tu contraseña', "Pediste recuperar tu contraseña. El enlace vence en 60 minutos.\nSi no lo pediste, ignora este correo: tu contraseña sigue igual.", ['nombre', 'enlace'], true],
        'codigo' => ['Código de ingreso', 'Tu código de ingreso', 'Escribe este código para terminar de ingresar. Vence en 10 minutos.', ['nombre', 'codigo'], true],
        'asignacion' => ['Te asignaron una incidencia', 'Te asignaron {clave}', "Hola, {nombre}:\nTe asignaron {clave} · {titulo}.", ['nombre', 'clave', 'titulo', 'enlace'], false],
        'resumen' => ['Resumen periódico', 'Tu resumen de avisos', "Hola, {nombre}. Esto pasó desde tu último resumen:\n{lista}", ['nombre', 'lista', 'enlace'], false],
        'hallazgo_critico' => ['Hallazgo crítico nuevo', '{titulo}', "Apareció un hallazgo crítico en {proyecto}.\nRevísalo y asígnalo: el plazo de corrección es corto.", ['titulo', 'proyecto', 'enlace'], false],
        'entrega_riesgo' => ['Entrega en riesgo', '{titulo}', "La entrega {version} de {proyecto} tiene puntos pendientes del Estándar mínimo.\nRevisa la pantalla Entrega antes de la fecha.", ['titulo', 'proyecto', 'version', 'enlace'], false],
    ];

    /** Correos de los avisos que usan una plantilla propia (el resto usa el texto del aviso). */
    public const BY_NOTICE = ['finding_critical' => 'hallazgo_critico', 'delivery_warning' => 'entrega_riesgo', 'issue_assigned' => 'asignacion'];

    /** Organización de una persona fuera de una organización (ingreso, recuperar): la suya si tiene una sola. */
    public static function orgOf(int $userId): ?string
    {
        $orgs = app(OrgContext::class)->runAsSystem(fn () => Membership::where('user_id', $userId)->where('status', 'activa')->pluck('org_id'));

        return $orgs->count() === 1 ? $orgs->first() : null;
    }

    /**
     * @param  array<string, string>  $vars
     * @return array{subject: string, lines: list<string>}
     */
    public static function render(string $key, array $vars, ?string $orgId = null): array
    {
        [, $subject, $body] = self::DEFAULTS[$key];
        $orgId ??= app(OrgContext::class)->orgId();
        // Se lee dentro de la organización (la seguridad por filas no deja leer otra), aunque el correo salga
        // fuera de una (ingreso, recuperar contraseña).
        $own = $orgId ? app(OrgContext::class)->runForOrg($orgId, fn () => EmailTemplate::where('key', $key)->first()) : null;
        if ($own) {
            [$subject, $body] = [$own->subject, $own->body];
        }
        $fill = fn (string $text) => preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => array_key_exists($m[1], $vars) ? strip_tags((string) $vars[$m[1]]) : $m[0], $text);
        $lines = array_values(array_filter(array_map(fn ($l) => trim($fill($l)), preg_split('/\r?\n/', strip_tags($body))), 'strlen'));

        return ['subject' => mb_substr(trim(strip_tags($fill($subject))), 0, 200), 'lines' => $lines];
    }
}
