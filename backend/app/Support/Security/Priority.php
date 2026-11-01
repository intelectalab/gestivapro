<?php

namespace App\Support\Security;

use App\Models\VulnIntel;

/**
 * Prioridad de un hallazgo (S4-6): parte de la severidad del motor y
 *  - si el CVE está en el catálogo KEV (ya se explota), es Crítica;
 *  - con EPSS de 10 % o más, sube un nivel;
 *  - en un activo de criticidad Alta o Crítica, sube un nivel;
 *  - con CVSS desde el umbral de «alta» (7,0 de fábrica) es al menos Alta, y desde el de «crítica»
 *    (9,0) en un activo de criticidad Alta o Crítica, es Crítica (S5, «Seguridad y entrega»).
 * Guarda el motivo para que se entienda por qué.
 */
class Priority
{
    private const LEVELS = ['baja', 'media', 'alta', 'critica'];

    private const NAMES = ['baja' => 'Baja', 'media' => 'Media', 'alta' => 'Alta', 'critica' => 'Crítica'];

    public const EPSS_THRESHOLD = 0.10;

    /** @return array{priority: string, reason: string} */
    /** @param  array{cvss_critical?: float, cvss_high?: float, epss_high?: int|float}  $settings */
    public static function compute(string $severity, ?string $cve, string $assetCriticality, ?VulnIntel $intel = null, ?float $cvss = null, array $settings = []): array
    {
        $epssThreshold = isset($settings['epss_high']) ? $settings['epss_high'] / 100 : self::EPSS_THRESHOLD;
        $importantAsset = in_array($assetCriticality, ['alta', 'critica'], true);
        $level = array_search($severity, self::LEVELS, true);
        $level = $level === false ? 1 : $level;
        $reasons = ['severidad '.mb_strtolower(self::NAMES[self::LEVELS[$level]])];

        if ($cve && $intel?->kev) {
            $level = 3;
            $reasons[] = 'está en el catálogo KEV (ya se explota)';
        } else {
            if ($cve && $intel?->epss !== null && $intel->epss >= $epssThreshold) {
                $level = min(3, $level + 1);
                $reasons[] = 'EPSS '.round($intel->epss * 100).' %';
            }
            if ($importantAsset) {
                $level = min(3, $level + 1);
                $reasons[] = 'activo de criticidad '.mb_strtolower(self::NAMES[$assetCriticality]);
            }
        }

        if ($cvss !== null && $level < 3) {
            if ($importantAsset && $cvss >= (float) ($settings['cvss_critical'] ?? 9.0)) {
                $level = 3;
                $reasons[] = 'CVSS '.number_format($cvss, 1, ',', '');
            } elseif ($level < 2 && $cvss >= (float) ($settings['cvss_high'] ?? 7.0)) {
                $level = 2;
                $reasons[] = 'CVSS '.number_format($cvss, 1, ',', '');
            }
        }

        $priority = self::LEVELS[$level];

        return ['priority' => $priority, 'reason' => self::NAMES[$priority].': '.implode(' + ', $reasons)];
    }
}
