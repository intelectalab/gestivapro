<?php

namespace App\Support\Delivery;

use App\Models\CiRun;
use App\Models\DeliveryCheck;
use App\Models\DeliveryOverride;
use App\Models\Finding;
use App\Models\Project;
use App\Models\Repository;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\Version;
use Illuminate\Support\Collection;

/**
 * Estándar mínimo de entrega (21 puntos: S1–S14 seguridad, F1–F7 funcionamiento), por versión (S5-7, S5-8):
 *  - automáticos: salen de los hallazgos abiertos, del último escaneo web (ZAP) de los últimos 30 días
 *    y del CI. Sin escaneo reciente no hay evidencia: el punto queda en ámbar, nunca en verde;
 *  - manuales: los marca alguien con «Verificar entrega», con evidencia, para esa versión;
 *  - mixtos (S9): tienen que pasar lo automático y además tener la evidencia manual.
 * Semáforo: rojo si algún punto falla; ámbar si falta evidencia; verde si cumplen los 21.
 * Los hallazgos abiertos desde la severidad configurada («Bloquea Producción desde») bloquean aparte.
 */
class Standard
{
    public const EVIDENCE_DAYS = 30;

    /** Puntos que piden ZAP «completo» (activo o de API) y no solo pasivo (S13-1). */
    public const FULL_ZAP = ['S1', 'S4', 'S5', 'S13'];

    private const CATEGORY = ['secret' => 'secreto', 'sca' => 'sca', 'sast' => 'sast', 'dast' => 'dast'];

    private const RANK = ['baja' => 0, 'media' => 1, 'alta' => 2, 'critica' => 3];

    /** @return list<array<string, mixed>> */
    public static function items(): array
    {
        static $items = null;

        return $items ??= json_decode((string) file_get_contents(resource_path('delivery/standard.json')), true)['items'];
    }

    /** @return array<string, mixed>|null */
    public static function item(string $code): ?array
    {
        return collect(self::items())->firstWhere('code', $code);
    }

    /** La versión que se evalúa: la «En curso» con la fecha más próxima; si no hay, la próxima planificada con fecha. */
    public function currentVersion(Project $project): ?Version
    {
        return Version::where('project_id', $project->id)->where('status', 'en_curso')->orderByRaw('release_on is null, release_on')->first()
            ?? Version::where('project_id', $project->id)->where('status', 'planificada')->whereNotNull('release_on')->orderBy('release_on')->first();
    }

    /** @return array<string, mixed> */
    public function evaluate(Project $project, ?Version $version = null): array
    {
        $version ??= $this->currentVersion($project);
        $open = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->get(['id', 'title', 'category', 'engine', 'rule_id', 'cwe', 'severity', 'priority', 'status', 'due_on']);
        $since = now()->subDays(self::EVIDENCE_DAYS);
        $assetIds = SecAsset::where('project_id', $project->id)->where('active', true)->pluck('id');
        $recentJobs = ScanJob::whereIn('asset_id', $assetIds)->where('status', 'terminado')->where('scope', 'principal')->where('finished_at', '>=', $since)->get(['id', 'engines', 'summary', 'finished_at', 'zap_mode']);
        $engines = $recentJobs->flatMap(fn (ScanJob $j) => (array) ($j->summary['motores'] ?? $j->engines ?? []))->unique();
        $lastZap = $recentJobs->filter(fn (ScanJob $j) => in_array('zap', (array) ($j->summary['motores'] ?? $j->engines ?? []), true))->max('finished_at');
        // S13-1: los puntos que piden ZAP «completo» cuentan solo con un ZAP activo o de API.
        $fullZap = $recentJobs->filter(fn (ScanJob $j) => ($j->zap_mode === 'activo' && in_array('zap', (array) ($j->summary['motores'] ?? $j->engines ?? []), true)) || in_array('zap_api', (array) ($j->summary['motores'] ?? $j->engines ?? []), true))->max('finished_at');
        $checks = $version ? DeliveryCheck::with('checker:id,name')->where('version_id', $version->id)->get()->keyBy('code') : collect();
        $ctx = ['open' => $open, 'engines' => $engines, 'zap' => $lastZap, 'zap_full' => $fullZap, 'project' => $project];

        $items = collect(self::items())->map(function (array $item) use ($ctx, $checks): array {
            [$result, $detail, $findings] = $this->auto($item, $ctx);
            $check = $checks[$item['code']] ?? null;
            if ($item['kind'] !== 'auto') {
                [$result, $detail] = match (true) {
                    $result === 'falla' => [$result, $detail],
                    $check?->result === 'falla' => ['falla', 'Marcado como no cumple por '.($check->checker?->name ?? 'alguien')],
                    $check?->result === 'cumple' => ['cumple', 'Con evidencia de '.($check->checker?->name ?? 'alguien').' el '.$check->checked_at->format('d/m')],
                    $item['kind'] === 'mixed' && $result === 'cumple' => ['pendiente', $detail.' · falta la evidencia manual'],
                    default => ['pendiente', $item['kind'] === 'mixed' ? $detail.' · falta la evidencia manual' : 'Falta marcarlo con evidencia'],
                };
            }

            return [
                'code' => $item['code'],
                'area' => $item['area'],
                'title' => $item['title'],
                'kind' => $item['kind'],
                'help_slug' => $item['help_slug'],
                'result' => $result, // cumple | falla | sin_evidencia | pendiente
                'detail' => $detail,
                'findings' => $findings,
                'check' => $check ? ['result' => $check->result, 'evidence' => $check->evidence, 'link' => $check->link, 'file_name' => $check->file_name, 'by' => $check->checker?->name, 'at' => $check->checked_at->toIso8601String()] : null,
            ];
        })->values();

        $blockFrom = DeliverySettings::forOrg($project->org_id)['block_from'];
        $blocking = $open->filter(fn (Finding $f) => self::RANK[$f->priority] >= self::RANK[$blockFrom])->sortByDesc(fn (Finding $f) => self::RANK[$f->priority])->values();
        $failing = $items->where('result', 'falla');
        $missing = $items->whereIn('result', ['pendiente', 'sin_evidencia']);
        $light = match (true) {
            $failing->isNotEmpty() || $blocking->isNotEmpty() => 'rojo',
            $missing->isNotEmpty() => 'ambar',
            default => 'verde',
        };
        $override = $version ? DeliveryOverride::where('version_id', $version->id)->orderByDesc('id')->first() : null;

        return [
            'version' => $version ? ['id' => $version->id, 'name' => $version->name, 'release_on' => $version->release_on?->toDateString(), 'status' => $version->status] : null,
            'light' => $light,
            'pass_count' => $items->where('result', 'cumple')->count(),
            'total' => $items->count(),
            'items' => $items,
            'blockers' => $items->whereIn('result', ['falla', 'pendiente', 'sin_evidencia'])->pluck('code')->values(),
            'blocking_findings' => $blocking->take(20)->map(fn (Finding $f) => ['id' => $f->id, 'title' => $f->title, 'priority' => $f->priority, 'due_on' => $f->due_on?->toDateString()])->values(),
            'blocking_count' => $blocking->count(),
            'block_from' => $blockFrom,
            'last_zap_at' => $lastZap?->toIso8601String(),
            'override' => $override ? ['reason' => $override->reason, 'by' => $override->user_name, 'at' => $override->created_at->toIso8601String()] : null,
        ];
    }

    /** ¿Se puede pasar a Producción? (sin forzar: semáforo distinto de rojo y sin hallazgos que bloqueen). */
    public function allowsProduction(array $evaluation): bool
    {
        return $evaluation['override'] !== null || ($evaluation['light'] !== 'rojo' && $evaluation['blocking_count'] === 0);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{open: Collection<int, Finding>, engines: Collection<int, string>, zap: mixed, project: Project}  $ctx
     * @return array{0: string, 1: string, 2: list<int>}
     */
    private function auto(array $item, array $ctx): array
    {
        $rules = $item['auto_rule'] ?? [];
        if ($rules === []) {
            return ['pendiente', '', []];
        }
        $fails = [];
        $findings = [];
        $noEvidence = [];
        $ok = [];

        foreach ($rules as $rule) {
            switch ($rule['type']) {
                case 'no_open_findings':
                    $filter = $rule['filter'] ?? [];
                    $match = $ctx['open']->filter(function (Finding $f) use ($filter): bool {
                        if (isset($filter['category']) && ! in_array($f->category, array_map(fn ($c) => self::CATEGORY[$c] ?? $c, $filter['category']), true)) {
                            return false;
                        }
                        if (isset($filter['cwe']) && ! in_array($f->cwe, $filter['cwe'], true)) {
                            return false;
                        }

                        return ! isset($filter['severity_min']) || self::RANK[$f->priority] >= self::RANK[$filter['severity_min']];
                    });
                    if ($match->isNotEmpty()) {
                        $fails[] = $match->count() === 1 ? '1 hallazgo abierto' : "{$match->count()} hallazgos abiertos";
                        $findings = [...$findings, ...$match->pluck('id')->all()];
                    } elseif ($ctx['engines']->isEmpty()) {
                        $noEvidence[] = 'sin escaneos en los últimos '.self::EVIDENCE_DAYS.' días';
                    } else {
                        $ok[] = 'sin hallazgos abiertos';
                    }
                    break;
                case 'zap_alert_absent':
                    $match = $ctx['open']->filter(fn (Finding $f) => $f->engine === 'zap' && in_array((string) $f->rule_id, $rule['alerts'], true));
                    if ($match->isNotEmpty()) {
                        $fails[] = 'ZAP lo encontró ('.$match->pluck('rule_id')->unique()->implode(', ').')';
                        $findings = [...$findings, ...$match->pluck('id')->all()];
                    } elseif (! $ctx['zap']) {
                        $noEvidence[] = 'sin escaneo web (ZAP) en los últimos '.self::EVIDENCE_DAYS.' días';
                    } elseif (in_array($item['code'], self::FULL_ZAP, true) && ! $ctx['zap_full']) {
                        $noEvidence[] = 'falta un ZAP activo o de API en los últimos '.self::EVIDENCE_DAYS.' días (el pasivo no alcanza para este punto)';
                    } else {
                        $ok[] = 'ZAP no lo encontró';
                    }
                    break;
                case 'ci_green':
                    $repo = Repository::where('project_id', $ctx['project']->id)->first();
                    $run = $repo ? CiRun::where('repository_id', $repo->id)->where('branch', $repo->default_branch)->where('result', '!=', 'en_curso')->orderByDesc('started_at')->orderByDesc('number')->first() : null;
                    match (true) {
                        ! $run => $noEvidence[] = $repo ? 'todavía no hay ejecuciones del CI' : 'conecta el repositorio en Código',
                        $run->result === 'correcto' => $ok[] = "CI #{$run->number} correcto",
                        default => $fails[] = "la última ejecución del CI (#{$run->number}) no pasó",
                    };
                    break;
            }
        }

        $findings = array_values(array_unique($findings));
        if ($fails !== []) {
            return ['falla', ucfirst(implode(' · ', $fails)), $findings];
        }
        if ($noEvidence !== []) {
            return ['sin_evidencia', ucfirst(implode(' · ', $noEvidence)), []];
        }

        return ['cumple', ucfirst(implode(' · ', array_unique($ok))), []];
    }
}
