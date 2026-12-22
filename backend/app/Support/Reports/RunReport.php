<?php

namespace App\Support\Reports;

use App\Models\AiVerification;
use App\Models\AiVerificationFinding;
use App\Models\AiVerificationItem;
use App\Models\Finding;
use App\Models\FindingOccurrence;
use App\Models\ScanJob;
use App\Models\User;
use App\Support\Organizations\Appearance;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * PDF del resultado de una corrida terminada (Perfiles y escaneos), para mandarlo al encargado:
 *  - escaneo de un runner, del CI o subido: resumen, conteo por prioridad y hallazgos con su estado al día de hoy;
 *  - análisis con IA (código, pantallas, ciberseguridad o avance): observaciones o historias, opinión de las otras IA y consenso.
 * Nunca lleva fragmentos de código (D-PDF-1): el encargado puede no tener acceso al repositorio.
 * Van todas las filas y los textos enteros (21/12/2026; antes, 200 filas y textos recortados): hasta 1000 por archivo y, si hay
 * más, en varios PDF. La huella SHA-256 del contenido va impresa en el pie (D-PDF-5).
 */
class RunReport
{
    /** Filas por archivo: con 1000 tarda unos 20 segundos y usa 240 MB; con todas las de un proyecto grande no alcanzaría la memoria. */
    public const MAX_ROWS = 1000;

    /** Filas por tabla: Dompdf es mucho más lento con una sola tabla enorme. */
    private const BLOCK = 50;

    /** Letras por fila de la columna ancha y de las angostas: una fila más alta que la hoja saldría cortada. */
    private const WIDE = 1500;

    private const NARROW = 900;

    /** Estados de un escaneo que se pueden descargar (D-PDF-3). */
    public const SCAN_READY = ['terminado'];

    /** Estados de un análisis con IA que se pueden descargar: terminado, o detenido (por el tope o por una persona) con un aviso (D-PDF-3). */
    public const AI_READY = ['terminado', 'en_tope', 'cancelado'];

    /** El avance del kit tiene su propio informe (Avance del kit › Descargar PDF). */
    public const AI_KINDS = ['completa', 'hallazgos', 'avance'];

    private const LEVEL_ORDER = ['critica' => 0, 'alta' => 1, 'media' => 2, 'baja' => 3];

    private const AI_STATUS = ['por_verificar' => 'Por verificar', 'confirmada' => 'Confirmada', 'descartada' => 'Descartada'];

    private const AI_OPINION = ['real' => 'Real', 'falso_positivo' => 'Falso positivo', 'dudoso' => 'Dudoso'];

    private const CONSENSUS = ['confirmada' => 'La mayoría confirma', 'rechazada' => 'La mayoría rechaza', 'empate' => 'Empate', 'sin_revisar' => 'Sin opinión de las otras IA'];

    private const VERDICT = ['cumple' => 'Cumple', 'parcial' => 'Cumple en parte', 'no_visto' => 'No se ve en el código', 'sin_codigo' => 'Sin código vinculado', 'sin_evidencia' => 'Sin evidencia', 'error' => 'No se pudo revisar', 'pendiente' => 'Sin revisar'];

    private const SOURCES = ['ci' => 'CI (integración continua)', 'subido' => 'Archivo subido a mano', 'manual' => 'Runner («Escanear ahora»)', 'diario' => 'Runner (programado cada día)', 'semanal' => 'Runner (programado cada semana)'];

    public function __construct(private readonly Appearance $appearance) {}

    /**
     * PDF de un escaneo terminado.
     *
     * @return array{0: string, 1: string} bytes del PDF y SHA-256 del archivo
     */
    public function scan(ScanJob $job, User $user, int $part = 1): array
    {
        return $this->pdf($this->scanHtml($job, $user, $part));
    }

    /**
     * PDF de un análisis con IA terminado (o detenido por el tope).
     *
     * @return array{0: string, 1: string}
     */
    public function ai(AiVerification $run, User $user, int $part = 1): array
    {
        return $this->pdf($this->aiHtml($run, $user, $part));
    }

    /** En cuántos PDF sale un resultado con estas filas. */
    public static function files(int $rows): int
    {
        return max(1, (int) ceil($rows / self::MAX_ROWS));
    }

    public static function scanFiles(ScanJob $job): int
    {
        return $job->isBranchScan() ? 1 : self::files(FindingOccurrence::where('job_id', $job->id)->count());
    }

    public static function aiFiles(AiVerification $run): int
    {
        return self::files(AiVerificationFinding::where('verification_id', $run->id)->count());
    }

    /** «analisis-ia-GC-9.pdf» o «analisis-ia-GC-9-parte-2-de-3.pdf». */
    public static function fileName(string $base, int $part, int $files): string
    {
        return $base.($files > 1 ? "-parte-{$part}-de-{$files}" : '').'.pdf';
    }

    /** Lo que va en el PDF de un escaneo (HTML antes de convertirlo). */
    public function scanHtml(ScanJob $job, User $user, int $part = 1): string
    {
        $job->loadMissing(['project', 'asset:id,name,kind,branch', 'runner:id,name', 'requester:id,name']);
        $branch = $job->isBranchScan();
        $rows = [];
        $total = 0;
        $byLevel = array_fill_keys(array_keys(self::LEVEL_ORDER), 0);
        $gone = [];
        if ($branch) {
            // Un escaneo de rama o de pull request no crea hallazgos: se muestra lo que trae frente a la rama principal.
            $diff = (array) ($job->branch_diff ?? []);
            foreach ((array) ($diff['new'] ?? []) as $i) {
                $level = $i['priority'] ?? $i['severity'] ?? 'media';
                $byLevel[$level] = ($byLevel[$level] ?? 0) + 1;
                $rows[] = ['level' => $level, 'title' => (string) ($i['title'] ?? ''), 'engine' => (string) ($i['engine'] ?? ''), 'where' => $this->where($i['file'] ?? null, $i['line'] ?? null, $i['location'] ?? null), 'status' => 'Nuevo en la rama', 'todo' => '', 'due' => null];
            }
            $total = (int) ($diff['new_count'] ?? count($rows));
            $gone = array_map(fn ($i) => ['title' => (string) ($i['title'] ?? ''), 'engine' => (string) ($i['engine'] ?? ''), 'where' => $this->where($i['file'] ?? null, $i['line'] ?? null, $i['location'] ?? null)], array_slice((array) ($diff['gone'] ?? []), 0, 50));
        } else {
            $ids = FindingOccurrence::where('job_id', $job->id)->pluck('finding_id');
            $findings = Finding::whereIn('id', $ids)->where('project_id', $job->project_id)
                ->get(['id', 'title', 'engine', 'severity', 'priority', 'status', 'file', 'line', 'location', 'package', 'package_version', 'fixed_version', 'description', 'due_on', 'cve', 'cwe']);
            $total = $findings->count();
            foreach ($findings as $f) {
                $level = $f->priority ?: $f->severity;
                $byLevel[$level] = ($byLevel[$level] ?? 0) + 1;
            }
            $rows = $findings->sortBy([fn ($a, $b) => (self::LEVEL_ORDER[$a->priority ?: $a->severity] ?? 9) <=> (self::LEVEL_ORDER[$b->priority ?: $b->severity] ?? 9), fn ($a, $b) => $a->id <=> $b->id])
                ->slice(($part - 1) * self::MAX_ROWS, self::MAX_ROWS)
                ->map(fn (Finding $f) => [
                    'level' => $f->priority ?: $f->severity,
                    'title' => $f->title.($f->cve ? " ({$f->cve})" : ($f->cwe ? " ({$f->cwe})" : '')),
                    'engine' => $f->engine,
                    'where' => $this->where($f->file, $f->line, $f->location ?: self::package($f)),
                    'status' => Finding::STATUSES[$f->status] ?? $f->status,
                    'todo' => $this->todo($f),
                    'due' => $f->due_on?->format('d/m/Y'),
                ])->values()->all();
        }

        $summary = (array) ($job->summary ?? []);
        $engines = implode(', ', (array) ($job->engines ?: ($summary['motores'] ?? []))) ?: '—';
        $info = [
            ['Activo', ($job->asset?->name ?? '—').($job->asset?->kind ? ' ('.$job->asset->kind.')' : '')],
            ['Origen', self::SOURCES[$job->source] ?? $job->source],
            ['Rama', $branch ? $this->branchLabel($job) : ($job->branch ?? $job->asset?->branch ?? '—')],
            ['Commit', $job->commit_sha ? substr($job->commit_sha, 0, 12) : '—'],
            ['Motores', $engines],
            ['Runner', $job->runner?->name ?? '—'],
            ['Pedido por', $job->requester?->name ?? ($job->source === 'ci' ? 'CI' : '—')],
            ['Empezó / terminó', ($job->started_at ?? $job->queued_at)?->format('d/m/Y H:i').' / '.$job->finished_at?->format('d/m/Y H:i')],
            ['Duración', $this->duration($job)],
            ['Resultado', $branch
                ? ($summary['nuevos'] ?? 0).' nuevos frente a la rama principal · '.($summary['ya_no_aparecen'] ?? 0).' ya no aparecen'
                : ($summary['nuevos'] ?? 0).' nuevos · '.($summary['repetidos'] ?? 0).' repetidos · '.($summary['cerrados'] ?? 0).' cerrados (ya no aparecen)'],
        ];
        if (($summary['componentes'] ?? 0) > 0) {
            $info[] = ['Componentes (SBOM)', (string) $summary['componentes']];
        }

        return $this->render('reports.run-scan', $job->project, $user, "Escaneo n.º {$job->id}", [
            'job' => $job, 'info' => $info, 'rows' => $rows, 'blocks' => $this->blocks($rows, $byLevel, ['todo' => self::NARROW, 'title' => self::NARROW], $part), 'part' => $part, 'files' => $branch ? 1 : self::files($total), 'total' => $total, 'byLevel' => $byLevel, 'branch' => $branch, 'gone' => $gone,
            'goneCount' => (int) ($job->branch_diff['gone_count'] ?? 0),
        ], [$job->id, $total, $part, $rows]);
    }

    /** Lo que va en el PDF de un análisis con IA (HTML antes de convertirlo). */
    public function aiHtml(AiVerification $run, User $user, int $part = 1): string
    {
        $run->loadMissing(['project', 'requester:id,name']);
        $summary = (array) ($run->summary ?? []);
        $name = match (true) {
            $run->kind === 'avance' => 'Avance (lo planificado frente al código)',
            $run->kind === 'hallazgos' => 'Ciberseguridad (revisión de hallazgos)',
            ($run->scope['focus'] ?? null) === 'pantallas' => 'Pantallas',
            default => 'Código',
        };

        $findings = AiVerificationFinding::with('finding:id,title,status,location,package,package_version')->where('verification_id', $run->id)->get();
        $total = $findings->count();
        $byLevel = array_fill_keys(array_keys(self::LEVEL_ORDER), 0);
        foreach ($findings as $f) {
            $byLevel[$f->severity] = ($byLevel[$f->severity] ?? 0) + 1;
        }
        $rows = $findings->sortBy([fn ($a, $b) => (self::LEVEL_ORDER[$a->severity] ?? 9) <=> (self::LEVEL_ORDER[$b->severity] ?? 9), fn ($a, $b) => $a->id <=> $b->id])
            ->slice(($part - 1) * self::MAX_ROWS, self::MAX_ROWS)
            ->map(fn (AiVerificationFinding $f) => [
                'level' => $f->severity,
                'title' => $f->requirement ?: ($f->finding?->title ?? ($f->kind === 'sospecha' ? 'Sospecha' : 'Mejora')),
                'where' => $this->where($f->file, $f->line, $f->finding ? ($f->finding->location ?: self::package($f->finding)) : null),
                'certainty' => $f->certainty,
                'evidence' => $f->evidence.($f->decision_note ? ' — Nota de quien decidió: '.$f->decision_note : ''),
                'test' => (string) ($f->suggested_test ?: $f->reproduction),
                'ai' => $f->ai_verdict ? (self::AI_OPINION[$f->ai_verdict] ?? $f->ai_verdict) : null,
                'consensus' => $this->consensus($f),
                'status' => self::AI_STATUS[$f->status] ?? $f->status,
                'finding' => $f->finding ? (Finding::STATUSES[$f->finding->status] ?? $f->finding->status) : null,
            ])->values()->all();

        $items = $run->kind === 'avance'
            ? AiVerificationItem::with('issue:id,number,title')->where('verification_id', $run->id)->orderBy('id')->limit(self::MAX_ROWS)->get()
                ->map(fn (AiVerificationItem $i) => [
                    'key' => $i->issue ? "{$run->project->key}-{$i->issue->number}" : '',
                    'title' => $i->issue?->title ?? '',
                    'verdict' => self::VERDICT[$i->verdict] ?? $i->verdict,
                    'note' => (string) $i->note,
                ])->all()
            : [];
        $itemsTotal = $run->kind === 'avance' ? AiVerificationItem::where('verification_id', $run->id)->count() : 0;

        $reviewers = collect($summary['reviewers'] ?? [])->map(fn ($r) => trim(($r['name'] ?? '?').' · '.($r['model'] ?? $r['provider'] ?? '')))->implode(', ');
        $folders = implode(', ', (array) ($run->scope['folders'] ?? []));
        $info = array_values(array_filter([
            ['Análisis', $name],
            ['IA que revisó', trim(($summary['provider'] ?? '?').' · '.($summary['model'] ?? '?'))],
            ['Otras IA', $reviewers !== '' ? $reviewers : 'Ninguna'],
            isset($run->scope['independent']) ? ['Revisión independiente', $run->scope['independent'] ? 'Sí' : 'No: no había una IA de otro proveedor que la del programador'] : null,
            $folders !== '' ? ['Carpetas', $folders] : null,
            // D-GRA: quien recibe el PDF tiene que saber qué no se miró.
            $run->kind === 'completa' && isset($run->scope['all_files']) ? ['Archivos revisados', ($run->scope['all_files'] ? 'Todos los archivos de código' : 'Solo código importante (sin pruebas, documentos ni datos'.(($run->scope['focus'] ?? null) === 'pantallas' ? ')' : ', traducciones ni estilos)'))
                .(($run->scope['changed_only'] ?? false) ? '; solo los que cambiaron desde la revisión anterior, si la hubo' : '')] : null,
            ($run->scope['note'] ?? '') !== '' ? ['Enfoque pedido', (string) $run->scope['note']] : null,
            in_array($run->kind, ['completa'], true) ? ['Partes revisadas', "{$run->parts_done} de {$run->parts_total}"] : null,
            ['Commit', $run->commit_sha ? substr($run->commit_sha, 0, 12) : '—'],
            ['Pedido por', $run->requester?->name ?? 'Programado'],
            ['Terminó', $run->finished_at?->format('d/m/Y H:i') ?? '—'],
            ['Tokens usados', number_format((int) $run->tokens_used, 0, ',', '.')],
        ]));

        $warnings = [];
        if ($run->status === 'en_tope') {
            $warnings[] = 'El análisis se detuvo al llegar al tope de IA: el resultado está incompleto. Revisó '.$run->parts_done.' de '.$run->parts_total.' partes.';
        } elseif ($run->status === 'cancelado') {
            $warnings[] = "Una persona detuvo el análisis: el resultado está incompleto. Revisó {$run->parts_done} de {$run->parts_total} partes.";
        } elseif ($run->parts_total > 0 && $run->parts_done < $run->parts_total) {
            $warnings[] = "Resultado incompleto: se revisaron {$run->parts_done} de {$run->parts_total} partes.";
        }
        $partErrors = count((array) ($summary['part_errors'] ?? []));
        if ($partErrors > 0) {
            $warnings[] = "{$partErrors} ".($partErrors === 1 ? 'parte no se pudo revisar o llegó incompleta' : 'partes no se pudieron revisar o llegaron incompletas').': lo que dicen esas partes puede faltar en este informe.';
        }
        if (isset($run->scope['independent']) && ! $run->scope['independent']) {
            $warnings[] = 'Revisión no independiente: la IA que revisó es del mismo proveedor que la del programador. Conviene que una persona revise el resultado.';
        }

        return $this->render('reports.run-ai', $run->project, $user, "Análisis con IA n.º {$run->id}", [
            'run' => $run, 'name' => $name, 'info' => $info, 'rows' => $rows, 'blocks' => $this->blocks($rows, $byLevel, ['evidence' => self::WIDE, 'test' => self::NARROW], $part), 'part' => $part, 'files' => self::files($total),
            'withOthers' => collect($rows)->contains(fn (array $r) => $r['consensus'] !== null), 'total' => $total, 'byLevel' => $byLevel, 'warnings' => $warnings,
            'items' => $items, 'itemsTotal' => $itemsTotal,
        ], [$run->id, $total, $part, $rows, $items]);
    }

    /**
     * Filas agrupadas por gravedad, en tablas de hasta 50. Un texto muy largo sigue en la fila de abajo en vez de cortarse.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $byLevel  total de cada gravedad en todo el resultado
     * @param  array<string, int>  $columns  letras por fila de cada columna de texto
     * @return list<array{level: string, from: int, to: int, count: int, rows: list<array<string, mixed>>}>
     */
    private function blocks(array $rows, array $byLevel, array $columns, int $part): array
    {
        $blocks = [];
        $before = ($part - 1) * self::MAX_ROWS;
        foreach (collect($rows)->groupBy('level') as $level => $list) {
            // Cuántas de esta gravedad salieron en los PDF anteriores.
            $higher = array_sum(array_filter($byLevel, fn (string $l) => (self::LEVEL_ORDER[$l] ?? 9) < (self::LEVEL_ORDER[$level] ?? 9), ARRAY_FILTER_USE_KEY));
            $from = max(0, $before - $higher) + 1;
            foreach ($list->chunk(self::BLOCK) as $chunk) {
                $lines = [];
                foreach ($chunk as $row) {
                    array_push($lines, ...self::lines($row, $columns));
                }
                $blocks[] = ['level' => (string) $level, 'from' => $from, 'to' => $from + $chunk->count() - 1, 'count' => max($byLevel[$level] ?? 0, $from + $chunk->count() - 1), 'rows' => $lines];
                $from += $chunk->count();
            }
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $columns
     * @return list<array<string, mixed>> la fila y, si algún texto no entra, sus continuaciones
     */
    private static function lines(array $row, array $columns): array
    {
        $pieces = array_map(fn (string $c) => explode("\n", self::wrap((string) $row[$c], $columns[$c])), array_combine(array_keys($columns), array_keys($columns)));
        $out = [];
        for ($i = 0; $i < max(array_map('count', $pieces)); $i++) {
            $out[] = array_map(fn (array $p) => $p[$i] ?? '', $pieces) + ['more' => $i > 0] + $row;
        }

        return $out;
    }

    /** Parte un texto en trozos de hasta $width letras (separados por saltos de línea) sin cortar palabras. */
    private static function wrap(string $text, int $width): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) <= $width ? $text : rtrim((string) preg_replace('/(.{1,'.$width.'})(?:\s|$)|(.{'.$width.'})/u', "$1$2\n", $text));
    }

    private static function package(Finding $f): string
    {
        return trim("{$f->package} {$f->package_version}");
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, mixed>  $fingerprint  lo que identifica el contenido (para la huella del pie)
     */
    private function render(string $view, mixed $project, User $user, string $title, array $data, array $fingerprint): string
    {
        $look = $this->appearance->current();

        return view($view, $data + [
            'project' => $project, 'title' => $title, 'max' => self::MAX_ROWS,
            'levels' => Finding::LEVELS_NAMES,
            'contentSha' => hash('sha256', (string) json_encode($fingerprint)),
            'brand' => $look['display_name'] ?? 'GestivaPro',
            'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', $look['primary'] ?? '') ? $look['primary'] : '#1D4F91',
            'generated' => now()->format('d/m/Y H:i'), 'today' => now()->format('d/m/Y'), 'by' => $user->name,
        ])->render();
    }

    /** @return array{0: string, 1: string} bytes del PDF y SHA-256 del archivo */
    private function pdf(string $html): array
    {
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

        return [$bytes, hash('sha256', $bytes)];
    }

    private function where(?string $file, mixed $line, ?string $location): string
    {
        if ($file) {
            return $file.($line ? ':'.$line : '');
        }

        return (string) $location;
    }

    /** Qué hacer con un hallazgo, sin fragmentos de código. */
    private function todo(Finding $f): string
    {
        if ($f->package && $f->fixed_version) {
            return "Actualizar {$f->package} a {$f->fixed_version} o más nueva.";
        }

        // Solo se quitan las etiquetas de formato: en «USER <usuario>» lo que va entre < > es parte del texto.
        return trim((string) preg_replace(['#</?(p|br|b|i|em|strong|ul|ol|li|a|code|pre|div|span|h[1-6])(\s[^>]*)?/?>#i', '/\s+/'], ' ', (string) $f->description));
    }

    private function consensus(AiVerificationFinding $f): ?string
    {
        if (! $f->consensus || $f->consensus === 'sin_revisar') {
            return null;
        }
        $raw = (array) ($f->second_opinion ?? []);
        $list = isset($raw['verdict']) ? [$raw] : array_values(array_filter($raw, 'is_array'));
        $total = count($list);
        $yes = count(array_filter($list, fn ($o) => ($o['verdict'] ?? null) === 'confirma'));
        $no = count(array_filter($list, fn ($o) => ($o['verdict'] ?? null) === 'rechaza'));

        return match ($f->consensus) {
            'confirmada' => "La mayoría confirma ({$yes} de {$total})",
            'rechazada' => "La mayoría rechaza ({$no} de {$total})",
            default => self::CONSENSUS[$f->consensus] ?? $f->consensus,
        };
    }

    /** «Pull request #12 · feature/x (no cambia los hallazgos de la rama principal)». */
    private function branchLabel(ScanJob $job): string
    {
        $parts = array_filter([$job->pr_number ? "Pull request #{$job->pr_number}" : null, $job->source_branch ?? $job->branch]);

        return implode(' · ', $parts).' (no cambia los hallazgos de la rama principal)';
    }

    private function duration(ScanJob $job): string
    {
        if (! $job->started_at || ! $job->finished_at) {
            return '—';
        }
        $s = (int) $job->started_at->diffInSeconds($job->finished_at);

        return $s >= 60 ? intdiv($s, 60).' min '.($s % 60).' s' : "{$s} s";
    }
}
