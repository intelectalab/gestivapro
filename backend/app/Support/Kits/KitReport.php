<?php

namespace App\Support\Kits;

use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
use App\Support\Ai\Providers;
use App\Support\Organizations\Appearance;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * S47 (KIT-05) · Informe del avance del kit para el programador: resumen por versión y por épica, una fila por historia
 * (estado según la IA y según la persona, qué falta y evidencia), comparación con la corrida anterior, qué IA evaluó,
 * cuánto costó y si la revisión fue independiente (RN-233). Excel, PDF con su SHA-256 y texto para Claude Code.
 */
class KitReport
{
    public const VERDICTS = ['cumple' => 'Hecho', 'parcial' => 'Parcial', 'no_visto' => 'Pendiente', 'sin_evidencia' => 'Sin evidencia', 'error' => 'No se pudo revisar', 'pendiente' => 'En revisión'];

    public const AGREEMENT = ['de_acuerdo' => 'De acuerdo', 'desacuerdo' => 'No de acuerdo'];

    /** Para comparar corridas: cuánto avanzó una historia. */
    private const RANK = ['sin_evidencia' => 0, 'no_visto' => 0, 'parcial' => 1, 'cumple' => 2];

    public function __construct(private readonly Appearance $appearance) {}

    /**
     * Código, versión, épica, prioridad y dependencias de cada historia del kit del proyecto.
     *
     * @return array<int, array{code: ?string, version: ?string, epic: ?string, priority: ?string, depends: list<string>}>
     */
    public function issueInfo(Project $project): array
    {
        $issues = Issue::where('project_id', $project->id)->get(['id', 'kit_code', 'title', 'version_id', 'parent_id', 'priority']);
        $versions = Version::where('project_id', $project->id)->pluck('name', 'id');
        $titles = $issues->pluck('title', 'id');
        $codes = $issues->pluck('kit_code', 'id');
        $deps = IssueDependency::where('project_id', $project->id)->get(['blocker_id', 'blocked_id'])->groupBy('blocked_id');
        $info = [];
        foreach ($issues->whereNotNull('kit_code') as $i) {
            $info[$i->id] = [
                'code' => $i->kit_code, 'version' => $i->version_id ? ($versions[$i->version_id] ?? null) : null, 'epic' => $i->parent_id ? ($titles[$i->parent_id] ?? null) : null,
                'priority' => $i->priority, 'depends' => collect($deps[$i->id] ?? [])->map(fn ($d) => $codes[$d->blocker_id] ?? null)->filter()->values()->all(),
            ];
        }

        return $info;
    }

    /**
     * @param  array<int, array<string, mixed>>  $info
     * @return array<string, mixed>
     */
    public function itemExtras(AiVerificationItem $item, array $info): array
    {
        $i = $info[$item->issue_id] ?? [];

        return [
            'code' => $i['code'] ?? null, 'version' => $i['version'] ?? null, 'epic' => $i['epic'] ?? null, 'priority' => $i['priority'] ?? null, 'depends' => $i['depends'] ?? [],
            'missing' => $item->missing, 'evidence_files' => $item->evidence_files ?? [], 'reused' => (bool) $item->reused,
            'agreement' => $item->agreement, 'agreement_note' => $item->agreement_note, 'agreement_at' => $item->agreement_at?->toIso8601String(),
        ];
    }

    /**
     * Resumen por versión y por épica, totales, comparación con la corrida anterior y texto de pendientes.
     *
     * @return array<string, mixed>
     */
    public function summary(AiVerification $run): array
    {
        $project = $run->project;
        $info = $this->issueInfo($project);
        $items = AiVerificationItem::where('verification_id', $run->id)->get();
        $group = function (string $key) use ($items, $info): array {
            $rows = [];
            foreach ($items as $it) {
                $name = $info[$it->issue_id][$key] ?? '(sin '.($key === 'version' ? 'versión' : 'épica').')';
                $rows[$name] ??= ['name' => $name, 'stories' => 0, 'cumple' => 0, 'parcial' => 0, 'no_visto' => 0, 'sin_evidencia' => 0, 'error' => 0];
                $rows[$name]['stories']++;
                $v = isset($rows[$name][$it->verdict]) ? $it->verdict : 'error';
                $rows[$name][$v]++;
            }
            ksort($rows, SORT_NATURAL);

            return array_values(array_map(fn ($r) => $r + ['pct' => $r['stories'] ? (int) round($r['cumple'] * 100 / $r['stories']) : 0], $rows));
        };
        $total = ['stories' => $items->count()];
        foreach (['cumple', 'parcial', 'no_visto', 'sin_evidencia', 'error'] as $v) {
            $total[$v] = $items->where('verdict', $v)->count();
        }
        $total['pct'] = $total['stories'] ? (int) round($total['cumple'] * 100 / $total['stories']) : 0;

        return [
            'by_version' => $group('version'), 'by_epic' => $group('epic'), 'total' => $total,
            'agreement' => ['de_acuerdo' => $items->where('agreement', 'de_acuerdo')->count(), 'desacuerdo' => $items->where('agreement', 'desacuerdo')->count()],
            'reused' => $items->where('reused', true)->count(),
            'comparison' => $this->comparison($run, $items, $info),
            'pending_markdown' => $this->markdown($run, $items, $info),
            'cost' => $this->cost($run),
            'reports' => array_values((array) ($run->summary['reports'] ?? [])),
        ];
    }

    /** Excel con hojas Resumen e Historias. */
    public function xlsx(AiVerification $run): string
    {
        $summary = $this->summary($run);
        $info = $this->issueInfo($run->project);
        $items = AiVerificationItem::with('issue:id,title')->where('verification_id', $run->id)->get()
            ->sortBy(fn ($i) => $info[$i->issue_id]['code'] ?? '', SORT_NATURAL)->values();
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Resumen');
        $rows = [['Avance del kit · '.$run->project->name.' ('.$run->project->key.')'], ['Fecha', $run->finished_at?->format('d/m/Y H:i')], ...$this->headerRows($run, $summary), [],
            ['Versión', 'Historias', 'Hecho', 'Parcial', 'Pendiente', 'Sin evidencia', 'No se pudo revisar', '% hecho']];
        foreach ($summary['by_version'] as $r) {
            $rows[] = [$r['name'], $r['stories'], $r['cumple'], $r['parcial'], $r['no_visto'], $r['sin_evidencia'], $r['error'], $r['pct']];
        }
        $t = $summary['total'];
        $rows[] = ['Total', $t['stories'], $t['cumple'], $t['parcial'], $t['no_visto'], $t['sin_evidencia'], $t['error'], $t['pct']];
        $this->fill($sheet, $rows);

        $stories = $book->createSheet();
        $stories->setTitle('Historias');
        $rows = [['Código', 'Estado según la IA', 'Estado según la persona', 'Versión', 'Épica', 'Título', 'Qué falta', 'Evidencia (archivos)', 'Prioridad', 'Depende de']];
        foreach ($items as $it) {
            $i = $info[$it->issue_id] ?? [];
            $rows[] = [$i['code'] ?? '', self::VERDICTS[$it->verdict] ?? $it->verdict, $it->agreement ? self::AGREEMENT[$it->agreement].($it->agreement_note ? ': '.$it->agreement_note : '') : 'Sin revisar',
                $i['version'] ?? '', $i['epic'] ?? '', (string) $it->issue?->title, (string) ($it->missing ?? ''), collect($it->evidence_files ?? [])->pluck('path')->implode(', '),
                ucfirst((string) ($i['priority'] ?? '')), implode(', ', $i['depends'] ?? [])];
        }
        $this->fill($stories, $rows);
        $book->setActiveSheetIndex(0);
        $tmp = tempnam(sys_get_temp_dir(), 'kit');
        (new Xlsx($book))->save($tmp);
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $data;
    }

    /**
     * PDF con su huella SHA-256, que queda guardada en la corrida (S47-6: sin verificación pública, es de uso interno).
     *
     * @return array{0: string, 1: string}
     */
    public function pdf(AiVerification $run, User $user): array
    {
        $summary = $this->summary($run);
        $info = $this->issueInfo($run->project);
        $items = AiVerificationItem::with('issue:id,title')->where('verification_id', $run->id)->get()
            ->sortBy(fn ($i) => $info[$i->issue_id]['code'] ?? '', SORT_NATURAL)->values();
        $look = $this->appearance->current();
        // Huella del contenido (va impresa en el PDF); la del archivo se guarda en la corrida.
        $contentSha = hash('sha256', json_encode([$run->id, $summary['total'], $summary['by_version'], $items->map(fn ($i) => [$info[$i->issue_id]['code'] ?? null, $i->verdict, $i->agreement, $i->missing])->all()]));
        $html = view('reports.kit', [
            'contentSha' => $contentSha,
            'run' => $run, 'project' => $run->project, 'summary' => $summary, 'items' => $items, 'info' => $info, 'header' => $this->headerRows($run, $summary),
            'verdicts' => self::VERDICTS, 'agreement' => self::AGREEMENT,
            'brand' => $look['display_name'] ?? 'GestivaPro', 'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', $look['primary'] ?? '') ? $look['primary'] : '#1D4F91',
            'generated' => now()->format('d/m/Y H:i'), 'by' => $user->name,
        ])->render();
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot([resource_path('views/reports')]);
        $options->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();
        $bytes = (string) $pdf->output();
        $sha = hash('sha256', $bytes);
        $reports = array_slice(array_values((array) ($run->summary['reports'] ?? [])), -19);
        $reports[] = ['sha256' => $sha, 'content_sha256' => $contentSha, 'at' => now()->toIso8601String(), 'by' => $user->name];
        $run->forceFill(['summary' => array_merge((array) $run->summary, ['reports' => $reports])])->save();

        return [$bytes, $sha];
    }

    /**
     * Qué IA evaluó, en qué modo, cuánto costó y si fue independiente.
     *
     * @param  array<string, mixed>  $summary
     * @return list<list<string>>
     */
    private function headerRows(AiVerification $run, array $summary): array
    {
        $main = $run->summary['main']['name'] ?? null;
        $ai = ($run->summary['provider'] ?? '?').' · '.($run->summary['model'] ?? '?').($main ? " (otra IA «{$main}», en vez de la IA del supervisor)" : '');
        $others = collect($run->summary['reviewers'] ?? [])->map(fn ($r) => ($r['name'] ?? '?').' ('.($r['provider'] ?? '?').')')->implode(', ');
        $generators = collect($run->summary['generators'] ?? [])->map(fn ($g) => Providers::LIST[$g]['label'] ?? $g)->implode(', ');
        $cost = $summary['cost'];

        return [
            ['IA que evaluó', $ai],
            ['Otras IA (votan cada criterio)', $others !== '' ? $others : 'Ninguna'],
            ['IA del programador', $generators !== '' ? $generators : 'Sin registrar'],
            ['Revisión independiente', ($run->scope['independent'] ?? true) ? 'Sí' : 'No: ninguna IA independiente disponible (RN-233)'],
            ['Evidencia', ($run->scope['evidence'] ?? '') === 'runner' ? 'Runner de código: archivos que citan el código de la historia y las palabras de sus criterios' : 'Commits y pull requests vinculados a cada historia'],
            ['Tokens usados', number_format((int) $run->tokens_used, 0, ',', '.')],
            ['Costo estimado (USD)', $cost['usd'] !== null ? number_format($cost['usd'], 2, ',', '.') : 'Sin precio configurado'],
            ['Historias con el veredicto anterior (sin cambios en sus archivos)', (string) $summary['reused']],
        ];
    }

    /** @return array{tokens: int, usd: float|null} */
    private function cost(AiVerification $run): array
    {
        $usd = $run->estimate_usd !== null && $run->estimate_tokens > 0 ? round((float) $run->estimate_usd * $run->tokens_used / $run->estimate_tokens, 2) : null;

        return ['tokens' => (int) $run->tokens_used, 'usd' => $usd];
    }

    /**
     * Qué subió y qué bajó respecto del avance del kit anterior que terminó.
     *
     * @param  Collection<int, AiVerificationItem>  $items
     * @param  array<int, array<string, mixed>>  $info
     * @return array{previous: ?array{id: int, finished_at: ?string}, up: list<array<string, string>>, down: list<array<string, string>>}
     */
    private function comparison(AiVerification $run, $items, array $info): array
    {
        $previous = AiVerification::where('project_id', $run->project_id)->where('kind', 'kit')->where('status', 'terminado')->where('id', '<', $run->id)->orderByDesc('id')->first();
        if (! $previous) {
            return ['previous' => null, 'up' => [], 'down' => []];
        }
        $before = AiVerificationItem::where('verification_id', $previous->id)->pluck('verdict', 'issue_id');
        $up = $down = [];
        foreach ($items as $it) {
            if (! isset($before[$it->issue_id], self::RANK[$it->verdict], self::RANK[$before[$it->issue_id]])) {
                continue;
            }
            $delta = self::RANK[$it->verdict] - self::RANK[$before[$it->issue_id]];
            $row = ['code' => (string) ($info[$it->issue_id]['code'] ?? ''), 'from' => self::VERDICTS[$before[$it->issue_id]], 'to' => self::VERDICTS[$it->verdict]];
            if ($delta > 0) {
                $up[] = $row;
            } elseif ($delta < 0) {
                $down[] = $row;
            }
        }

        return ['previous' => ['id' => $previous->id, 'finished_at' => $previous->finished_at?->toIso8601String()], 'up' => $up, 'down' => $down];
    }

    /**
     * «Copiar pendientes para el programador»: las historias no hechas, lo que falta y la evidencia, listo para pegar.
     *
     * @param  Collection<int, AiVerificationItem>  $items
     * @param  array<int, array<string, mixed>>  $info
     */
    private function markdown(AiVerification $run, $items, array $info): string
    {
        $pending = $items->filter(fn ($i) => in_array($i->verdict, ['parcial', 'no_visto', 'sin_evidencia'], true) && $i->agreement !== 'desacuerdo')
            ->sortBy(fn ($i) => $info[$i->issue_id]['code'] ?? '', SORT_NATURAL);
        $titles = Issue::whereIn('id', $pending->pluck('issue_id')->all() ?: [0])->pluck('title', 'id');
        $lines = ["# Pendientes del kit · {$run->project->key}", '', 'Avance del kit con IA del '.($run->finished_at?->format('d/m/Y') ?? now()->format('d/m/Y')).'. Historias que todavía no están hechas:', ''];
        foreach ($pending as $it) {
            $code = $info[$it->issue_id]['code'] ?? '?';
            $lines[] = "## {$code} · ".($titles[$it->issue_id] ?? '').' ('.mb_strtolower(self::VERDICTS[$it->verdict]).')';
            if ($it->missing) {
                $lines[] = "Qué falta: {$it->missing}";
            }
            foreach (collect($it->criteria ?? [])->where('met', false) as $c) {
                $lines[] = '- [ ] '.Str::limit((string) ($c['text'] ?? ''), 300);
            }
            if (! empty($it->evidence_files)) {
                $lines[] = 'Archivos revisados: '.collect($it->evidence_files)->pluck('path')->take(10)->implode(', ');
            }
            $lines[] = '';
        }
        if ($pending->isEmpty()) {
            $lines[] = 'No hay historias pendientes.';
        }
        $lines[] = 'Pon el código de cada historia en la rama, el commit y el título del PR (por ejemplo «ENT-01: …»).';

        return implode("\n", $lines);
    }

    /** @param  list<list<mixed>>  $rows */
    private function fill($sheet, array $rows): void
    {
        $r = 1;
        foreach ($rows as $row) {
            $c = 1;
            foreach ($row as $v) {
                $cell = $sheet->getCell([$c++, $r]);
                is_int($v) || is_float($v) ? $cell->setValue($v) : $cell->setValueExplicit(self::safe($v), DataType::TYPE_STRING);
            }
            $r++;
        }
        $sheet->getStyle('A1')->getFont()->setBold(true);
        foreach (range(1, 10) as $c) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
    }

    private static function safe(mixed $v): string
    {
        $s = $v === null ? '' : (string) $v;

        return preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : $s;
    }
}
