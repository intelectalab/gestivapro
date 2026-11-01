<?php

namespace App\Support\Sbom;

/**
 * Política de licencias de la organización (S10-3) y lectura de expresiones SPDX (S10-4):
 *  - cada licencia cae en un grupo (permisivas, copyleft débil, copyleft fuerte, de red, sin licencia, otras);
 *  - cada grupo tiene un estado: permitida, revisar o prohibida (lo elige la organización);
 *  - «A OR B»: se puede elegir, vale la más permisiva; «A AND B»: hay que cumplir ambas, vale la más restrictiva.
 */
class Licenses
{
    public const GROUPS = [
        'permisivas' => ['Permisivas', 'MIT, Apache-2.0, BSD, ISC'],
        'debiles' => ['Copyleft débil', 'LGPL-2.1, LGPL-3.0, MPL-2.0, EPL'],
        'fuertes' => ['Copyleft fuerte', 'GPL-2.0, GPL-3.0'],
        'red' => ['Copyleft de red', 'AGPL-3.0'],
        'sin' => ['Sin licencia declarada', '—'],
        'otras' => ['Otras licencias', 'Cualquier otra'],
    ];

    public const DEFAULT_POLICY = ['permisivas' => 'permitida', 'debiles' => 'revisar', 'fuertes' => 'prohibida', 'red' => 'prohibida', 'sin' => 'revisar', 'otras' => 'revisar'];

    private const RANK = ['permitida' => 0, 'revisar' => 1, 'prohibida' => 2];

    private const PERMISSIVE = ['MIT', 'MIT-0', 'APACHE-2.0', 'BSD-2-CLAUSE', 'BSD-3-CLAUSE', 'BSD-3-CLAUSE-CLEAR', '0BSD', 'ISC', 'ZLIB', 'UNLICENSE', 'CC0-1.0', 'PYTHON-2.0', 'PSF-2.0', 'BSL-1.0', 'X11', 'POSTGRESQL', 'BLUEOAK-1.0.0', 'WTFPL'];

    public static function group(string $id): string
    {
        $u = strtoupper(trim($id, ' ()'));
        if ($u === '' || in_array($u, ['NOASSERTION', 'NONE', 'UNKNOWN'], true)) {
            return 'sin';
        }
        if (in_array($u, self::PERMISSIVE, true)) {
            return 'permisivas';
        }

        return match (true) {
            str_starts_with($u, 'AGPL') => 'red',
            str_starts_with($u, 'LGPL'), str_starts_with($u, 'MPL'), str_starts_with($u, 'EPL'), str_starts_with($u, 'CDDL'), str_starts_with($u, 'EUPL') => 'debiles',
            str_starts_with($u, 'GPL') => 'fuertes',
            default => 'otras',
        };
    }

    /**
     * Estado de una expresión SPDX con la política dada.
     *
     * @param  array<string, string>  $policy
     */
    public static function status(?string $expression, array $policy): string
    {
        $policy += self::DEFAULT_POLICY;
        $expr = trim((string) $expression);
        if ($expr === '') {
            return $policy['sin'];
        }
        // «OR» separa alternativas (vale la mejor); dentro, «AND» une obligaciones (vale la peor).
        $best = null;
        foreach (preg_split('/\s+OR\s+/i', str_replace(['(', ')'], ' ', $expr)) as $alternative) {
            $worst = 'permitida';
            foreach (preg_split('/\s+AND\s+/i', trim($alternative)) as $id) {
                $id = trim(preg_replace('/\s+WITH\s+.*/i', '', $id));
                $s = $policy[self::group(str_replace('+', '', $id))];
                $worst = self::RANK[$s] > self::RANK[$worst] ? $s : $worst;
            }
            $best = $best === null || self::RANK[$worst] < self::RANK[$best] ? $worst : $best;
        }

        return $best ?? $policy['sin'];
    }
}
