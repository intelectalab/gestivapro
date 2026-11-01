<?php

namespace App\Support\Delivery;

use App\Models\OrgSetting;
use App\Support\Organizations\OrgSettings;

/**
 * Valores de «Seguridad y entrega» de una organización (plazos, prioridad, bloqueo y avisos).
 * Sirve también fuera de una petición (comandos, sincronización de EPSS/KEV), donde no hay
 * una organización en el contexto: se lee directo por su id.
 */
class DeliverySettings
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /** @return array<string, mixed> */
    public static function forOrg(string $orgId): array
    {
        if (! isset(self::$cache[$orgId])) {
            $stored = OrgSetting::withoutGlobalScopes()->where('org_id', $orgId)->where('key', 'delivery')->value('value');
            $stored = is_string($stored) ? json_decode($stored, true) : $stored;
            $defaults = OrgSettings::DEFAULTS['delivery'];
            self::$cache[$orgId] = array_merge($defaults, array_intersect_key((array) $stored, $defaults));
        }

        return self::$cache[$orgId];
    }

    public static function forget(?string $orgId = null): void
    {
        if ($orgId === null) {
            self::$cache = [];
        } else {
            unset(self::$cache[$orgId]);
        }
    }

    /** Días del plazo de corrección según la prioridad. */
    public static function slaDays(string $orgId, string $priority): int
    {
        return (int) (self::forOrg($orgId)['sla_'.$priority] ?? 90);
    }
}
