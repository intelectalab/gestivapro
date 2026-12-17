<?php

namespace App\Support\Code;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Str;

/**
 * Qué incidencias menciona un texto de código (mensaje de commit, título o descripción de un PR, nombre de rama):
 *  - por la clave del proyecto: PCL-87, «pcl-87-rama»;
 *  - S46 (KIT-03, RN-231): por el código de una historia vigente del kit: ENT-01, «S29 (PRU-01)», «feature/ent-01-…».
 * Palabra completa y sin distinguir mayúsculas: «XENT-012» no menciona a ENT-01.
 */
class IssueMentions
{
    /** Un código suelto: letras y números, guion y número, sin letra o número pegado antes ni número pegado después. */
    private const TOKEN = '/(?<![A-Za-z0-9])([A-Za-z][A-Za-z0-9]{0,9})-(\d{1,7})(?!\d)/';

    /** @return list<int> ids de las incidencias del proyecto mencionadas */
    public static function find(Project $project, string $text): array
    {
        if (preg_match_all(self::TOKEN, $text, $m, PREG_SET_ORDER) === 0) {
            return [];
        }
        $key = Str::upper($project->key);
        $numbers = $codes = [];
        foreach ($m as [, $prefix, $number]) {
            $prefix = Str::upper($prefix);
            if ($prefix === $key) {
                $numbers[(int) $number] = true;
            }
            $codes[$prefix.'-'.$number] = true;
        }

        $ids = $numbers === [] ? [] : Issue::where('project_id', $project->id)->whereIn('number', array_keys($numbers))->pluck('id')->all();
        $kit = Issue::where('project_id', $project->id)->where('kit_status', 'vigente')->whereIn('kit_code', array_keys($codes))->pluck('id')->all();

        return array_values(array_unique(array_map('intval', array_merge($ids, $kit))));
    }
}
