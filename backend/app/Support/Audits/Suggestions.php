<?php

namespace App\Support\Audits;

use App\Models\Audit;
use App\Models\AuditControl;
use App\Models\Finding;
use Illuminate\Support\Collection;

/**
 * Sugerencias de resultado de controles desde los hallazgos abiertos de la auditoría (S13-6):
 * un hallazgo abierto con un CWE de la categoría sugiere «No cumple» en el control de OWASP Top 10
 * (o de API Top 10). Solo sugiere: el auditor confirma con su evidencia.
 * El mapa CWE → categoría sigue la tabla que publica OWASP para el Top 10 2021 (parcial: los CWE más comunes).
 */
class Suggestions
{
    /** @var array<string, list<int>> */
    private const TOP10 = [
        'A01' => [22, 23, 35, 59, 200, 201, 219, 264, 275, 276, 284, 285, 352, 359, 377, 402, 425, 441, 497, 538, 540, 548, 552, 566, 601, 639, 651, 668, 706, 862, 863, 913, 922, 1275],
        'A02' => [261, 296, 310, 319, 321, 322, 323, 324, 325, 326, 327, 328, 329, 330, 331, 335, 336, 337, 338, 340, 347, 523, 720, 757, 759, 760, 780, 818, 916],
        'A03' => [20, 74, 75, 77, 78, 79, 80, 83, 87, 88, 89, 90, 91, 93, 94, 95, 96, 97, 98, 99, 113, 116, 138, 184, 470, 471, 564, 610, 643, 644, 652, 917],
        'A05' => [2, 11, 13, 15, 16, 260, 315, 520, 526, 537, 541, 547, 611, 614, 693, 756, 776, 942, 1004, 1021, 1032, 1174],
        'A07' => [255, 259, 287, 288, 290, 294, 295, 297, 300, 302, 304, 306, 307, 346, 384, 521, 613, 620, 640, 798, 940, 1216],
        'A08' => [345, 353, 426, 494, 502, 565, 784, 829, 830, 915],
        'A09' => [117, 223, 532, 778],
        'A10' => [918],
    ];

    /** @var array<string, list<int>> */
    public const API10 = [
        'API1' => [639, 284, 285, 566],
        'API2' => [287, 306, 307, 521, 798, 613],
        'API3' => [213, 915],
        'API4' => [400, 770, 799],
        'API5' => [862, 863, 285],
        'API7' => [918],
        'API8' => [16, 693, 942, 1021, 2],
    ];

    /**
     * @param  Collection<int, AuditControl>  $controls
     * @param  Collection<int, Finding>  $findings  los incluidos en el informe
     * @return array<int, array{result: string, reason: string}> por id de control
     */
    public static function for(Audit $audit, Collection $controls, Collection $findings): array
    {
        $open = $findings->filter(fn (Finding $f) => $f->isOpen());
        $out = [];
        foreach ($controls as $control) {
            $map = match ($control->standard->code) {
                'OWASP10' => self::TOP10[$control->code] ?? null,
                'OWASPAPI10' => self::API10[$control->code] ?? null,
                default => null,
            };
            $hits = collect();
            if ($control->standard->code === 'OWASP10' && $control->code === 'A06') {
                $hits = $open->filter(fn (Finding $f) => in_array($f->category, ['sca', 'sospecha'], true));
            } elseif ($map) {
                $hits = $open->filter(fn (Finding $f) => $f->cwe && in_array((int) preg_replace('/\D/', '', $f->cwe), $map, true));
            }
            if ($hits->isNotEmpty()) {
                $out[$control->id] = [
                    'result' => 'no_cumple',
                    'reason' => 'Sugerido por '.$hits->count().' '.($hits->count() === 1 ? 'hallazgo abierto' : 'hallazgos abiertos').': '.$hits->take(3)->map(fn (Finding $f) => "#{$f->id} {$f->title}")->implode('; '),
                ];
            }
        }

        return $out;
    }
}
