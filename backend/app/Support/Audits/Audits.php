<?php

namespace App\Support\Audits;

use App\Models\Audit;
use App\Models\AuditControl;
use App\Models\AuditFinding;
use App\Models\AuditResult;
use App\Models\AuditStandard;
use App\Models\Finding;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Delivery\Findings;
use App\Support\Organizations\OrgSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Lógica de una auditoría (S11-2, S11-3):
 *  - controles a evaluar: los de cada norma del alcance hasta el nivel elegido (ASVS 1, 2 o 3);
 *  - puntaje por dimensión: cumple 1, parcial 0,5, no cumple 0; «no aplica» no cuenta. El total es
 *    el promedio de las dimensiones con datos; dictamen Aprobado desde 80, Con observaciones desde 60
 *    (ajustable por organización). Con un hallazgo crítico abierto en el informe no puede ser Aprobado;
 *  - hallazgos: los de los activos del alcance (abiertos, o cerrados después de empezar) y los de pentest.
 */
class Audits
{
    public const DEFAULTS = ['pass' => 80, 'observe' => 60, 'validity_months' => 12];

    public function __construct(private readonly OrgSettings $settings) {}

    /** @return array{pass: int, observe: int, validity_months: int} */
    public function thresholds(): array
    {
        $stored = $this->settings->get('audits');

        return ['pass' => (int) ($stored['pass'] ?? 80), 'observe' => (int) ($stored['observe'] ?? 60), 'validity_months' => (int) ($stored['validity_months'] ?? 12)];
    }

    /** Siguiente código del año: AUD-2026-001, AUD-2026-002… (sin reusar). */
    public static function nextCode(): string
    {
        $year = now()->year;
        $last = Audit::where('code', 'like', "AUD-{$year}-%")->orderByDesc('code')->value('code');
        $n = $last ? ((int) substr($last, -3)) + 1 : 1;

        return sprintf('AUD-%d-%03d', $year, $n);
    }

    /** @return Collection<int, AuditControl> */
    public function controls(Audit $audit): Collection
    {
        return $this->controlsQuery($audit)?->with('standard:id,code,name,version,dimension')->orderBy('standard_id')->orderBy('sort')->get() ?? collect();
    }

    /** Consulta de los controles del alcance (null si la auditoría todavía no tiene normas). */
    private function controlsQuery(Audit $audit): ?Builder
    {
        $scopes = $audit->scopes()->with('standard')->get();
        if ($scopes->isEmpty()) {
            return null;
        }

        return AuditControl::query()->where(function ($q) use ($scopes) {
            foreach ($scopes as $scope) {
                $q->orWhere(fn ($s) => $s->where('standard_id', $scope->standard_id)->when($scope->standard->has_levels && $scope->level, fn ($l) => $l->where('level', '<=', $scope->level)));
            }
        });
    }

    /**
     * @return array{dimensions: array<string, float|null>, total: float|null, verdict: string|null, capped: bool, evaluated: int, total_controls: int, pending: int, missing_evidence: int, by_standard: list<array<string, mixed>>}
     */
    public function score(Audit $audit): array
    {
        $controls = $this->controls($audit);
        $results = AuditResult::where('audit_id', $audit->id)->get()->keyBy('control_id');
        $sums = [];
        $byStandard = [];
        $missing = 0;
        foreach ($controls as $control) {
            $std = $control->standard;
            $byStandard[$std->id] ??= ['code' => $std->code, 'name' => $std->name, 'version' => $std->version, 'cumple' => 0, 'parcial' => 0, 'no_cumple' => 0, 'no_aplica' => 0, 'pendiente' => 0, 'points' => 0.0, 'counted' => 0];
            $result = $results[$control->id] ?? null;
            if (! $result) {
                $byStandard[$std->id]['pendiente']++;

                continue;
            }
            $byStandard[$std->id][$result->result]++;
            if (in_array($result->result, ['parcial', 'no_cumple'], true) && trim((string) $result->evidence) === '' && ! $result->file_id) {
                $missing++;
            }
            if ($result->result === 'no_aplica') {
                continue;
            }
            $points = ['cumple' => 1.0, 'parcial' => 0.5, 'no_cumple' => 0.0][$result->result];
            $dimension = $control->dimension ?? $std->dimension;
            $sums[$dimension] ??= [0.0, 0];
            $sums[$dimension][0] += $points;
            $sums[$dimension][1]++;
            $byStandard[$std->id]['points'] += $points;
            $byStandard[$std->id]['counted']++;
        }

        $dimensions = [];
        foreach (array_keys(AuditStandard::DIMENSIONS) as $key) {
            $dimensions[$key] = isset($sums[$key]) && $sums[$key][1] > 0 ? round($sums[$key][0] / $sums[$key][1] * 100, 1) : null;
        }
        $withData = array_filter($dimensions, fn ($v) => $v !== null);
        $total = $withData ? round(array_sum($withData) / count($withData), 1) : null;
        $t = $this->thresholds();
        $verdict = $total === null ? null : ($total >= $t['pass'] ? 'aprobado' : ($total >= $t['observe'] ? 'observaciones' : 'no_aprobado'));
        $capped = false;
        if ($verdict === 'aprobado' && $this->openCriticalIncluded($audit)) {
            $verdict = 'observaciones';
            $capped = true;
        }
        $evaluated = $controls->filter(fn ($c) => isset($results[$c->id]))->count();

        return [
            'dimensions' => $dimensions,
            'total' => $total,
            'verdict' => $verdict,
            'capped' => $capped,
            'evaluated' => $evaluated,
            'total_controls' => $controls->count(),
            'pending' => $controls->count() - $evaluated,
            'missing_evidence' => $missing,
            'by_standard' => array_values(array_map(function ($s) {
                $s['score'] = $s['counted'] > 0 ? round($s['points'] / $s['counted'] * 100, 1) : null;
                unset($s['points'], $s['counted']);

                return $s;
            }, $byStandard)),
        ];
    }

    /** Hallazgos candidatos al informe, con si están incluidos y los datos del pentest. */
    public function findings(Audit $audit): Collection
    {
        $links = AuditFinding::where('audit_id', $audit->id)->get()->keyBy('finding_id');
        $assetIds = $audit->asset_ids ?: [];
        $since = $audit->started_at ?? $audit->created_at;
        $query = Finding::with('asset:id,name')->where('project_id', $audit->project_id)
            ->where(fn ($q) => $q
                ->whereIn('id', $links->keys()->all() ?: [0])
                ->orWhere(fn ($s) => $s->whereIn('asset_id', $assetIds ?: [0])->where(fn ($o) => $o->whereIn('status', Finding::OPEN)->orWhere('closed_at', '>=', $since))));

        $rank = ['critica' => 0, 'alta' => 1, 'media' => 2, 'baja' => 3];

        return $query->limit(1000)->get()
            ->map(function (Finding $f) use ($links) {
                $link = $links[$f->id] ?? null;
                $f->setAttribute('included', $link?->included ?? $f->isOpen());
                $f->setAttribute('pentest', (bool) $link?->pentest);
                $f->setAttribute('retest', $link?->retest);
                $f->setAttribute('evidence_file_id', $link?->file_id);

                return $f;
            })
            ->sortBy(fn (Finding $f) => [$f->included ? 0 : 1, $rank[$f->priority] ?? 9, $f->id])->values();
    }

    public function openCriticalIncluded(Audit $audit): bool
    {
        return $this->findings($audit)->contains(fn (Finding $f) => $f->included && $f->isOpen() && $f->priority === 'critica');
    }

    public function setIncluded(Audit $audit, Finding $finding, bool $included, User $actor): void
    {
        $link = AuditFinding::firstOrNew(['audit_id' => $audit->id, 'finding_id' => $finding->id]);
        $link->included = $included;
        $link->created_by ??= $actor->id;
        $link->save();
    }

    /**
     * Hallazgo de pentest cargado por el auditor: queda como hallazgo del proyecto (con plazo,
     * incidencia y avisos como cualquiera) y unido a la auditoría con su re-test.
     *
     * @param  array{asset_id: int, title: string, severity: string, description?: string|null, cwe?: string|null, location?: string|null}  $data
     */
    public function addPentest(Audit $audit, array $data, ?int $fileId, User $actor): Finding
    {
        if (! in_array((int) $data['asset_id'], array_map('intval', $audit->asset_ids ?: []), true)) {
            throw new RuntimeException('Ese activo no está en el alcance de la auditoría.');
        }
        $asset = SecAsset::where('project_id', $audit->project_id)->findOrFail($data['asset_id']);
        $finding = new Finding([
            'project_id' => $audit->project_id,
            'asset_id' => $asset->id,
            'fingerprint' => hash('sha256', 'pentest|'.$audit->id.'|'.Str::uuid()),
            'title' => $data['title'],
            'category' => 'pentest',
            'engine' => 'pentest',
            'cwe' => $data['cwe'] ?? null,
            'severity' => $data['severity'],
            'priority' => $data['severity'],
            'priority_reason' => "Pentest manual de {$audit->code}",
            'status' => 'nuevo',
            'location' => $data['location'] ?? null,
            'description' => $data['description'] ?? null,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        $finding->due_on = Findings::dueOn($audit->org_id, $data['severity'], now());
        $finding->save();
        Findings::log($finding, $actor, "Lo cargó como pentest manual en {$audit->code}");
        AuditFinding::create(['audit_id' => $audit->id, 'finding_id' => $finding->id, 'included' => true, 'pentest' => true, 'retest' => 'no_iniciado', 'file_id' => $fileId, 'created_by' => $actor->id]);

        return $finding;
    }

    /** Re-test de un hallazgo de pentest: «Corregido» lo cierra; «No corregido» lo devuelve a corrección. */
    public function retest(Audit $audit, Finding $finding, string $retest, User $actor): void
    {
        $link = AuditFinding::where('audit_id', $audit->id)->where('finding_id', $finding->id)->where('pentest', true)->first();
        if (! $link) {
            throw new RuntimeException('El re-test es solo para hallazgos de pentest de esta auditoría.');
        }
        $link->update(['retest' => $retest]);
        if ($retest === 'corregido' && $finding->isOpen()) {
            $finding->forceFill(['status' => 'cerrado', 'closed_at' => now()])->save();
            Findings::log($finding, $actor, "Re-test de {$audit->code}: corregido, se cierra");
        } elseif ($retest === 'no_corregido') {
            $finding->forceFill(['status' => 'en_correccion', 'closed_at' => null])->save();
            Findings::log($finding, $actor, "Re-test de {$audit->code}: no corregido");
        }
    }

    /** Avance para el portal y la lista: % de controles evaluados. */
    public function progress(Audit $audit): int
    {
        $query = $this->controlsQuery($audit);
        $total = $query ? (clone $query)->count() : 0;
        if ($total === 0) {
            return 0;
        }
        $evaluated = AuditResult::where('audit_id', $audit->id)->whereIn('control_id', $query->select('id'))->count();

        return (int) round($evaluated / $total * 100);
    }
}
