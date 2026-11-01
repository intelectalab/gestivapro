<?php

namespace App\Support\Security;

use App\Models\VulnIntel;

/**
 * Prioridad de un hallazgo (S4-6): parte de la severidad del motor y
 *  - si el CVE está en el catálogo KEV (ya se explota), es Crítica;
 *  - con EPSS de 10 % o más, sube un nivel;
 *  - en un activo de criticidad Alta o Crítica, sube un nivel.
 * Guarda el motivo para que se entienda por qué.
 */
class Priority
{
    private const LEVELS = ['baja', 'media', 'alta', 'critica'];

    private const NAMES = ['baja' => 'Baja', 'media' => 'Media', 'alta' => 'Alta', 'critica' => 'Crítica'];

    public const EPSS_THRESHOLD = 0.10;

    /** @return array{priority: string, reason: string} */
    public static function compute(string $severity, ?string $cve, string $assetCriticality, ?VulnIntel $intel = null): array
    {
        $level = array_search($severity, self::LEVELS, true);
        $level = $level === false ? 1 : $level;
        $reasons = ['severidad '.mb_strtolower(self::NAMES[self::LEVELS[$level]])];

        if ($cve && $intel?->kev) {
            $level = 3;
            $reasons[] = 'está en el catálogo KEV (ya se explota)';
        } else {
            if ($cve && $intel?->epss !== null && $intel->epss >= self::EPSS_THRESHOLD) {
                $level = min(3, $level + 1);
                $reasons[] = 'EPSS '.round($intel->epss * 100).' %';
            }
            if (in_array($assetCriticality, ['alta', 'critica'], true)) {
                $level = min(3, $level + 1);
                $reasons[] = 'activo de criticidad '.mb_strtolower(self::NAMES[$assetCriticality]);
            }
        }

        $priority = self::LEVELS[$level];

        return ['priority' => $priority, 'reason' => self::NAMES[$priority].': '.implode(' + ', $reasons)];
    }
}
