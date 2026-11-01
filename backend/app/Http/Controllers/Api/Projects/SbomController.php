<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\Project;
use App\Models\SbomChange;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Organizations\OrgSettings;
use App\Support\Sbom\Licenses;
use App\Support\Sbom\Sbom;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Proyecto · Seguridad · Componentes y licencias (S10): inventario vigente por activo, historial de
 * cambios, vulnerabilidades abiertas de cada componente, exportar CycloneDX / SPDX y la política de
 * licencias de la organización (la cambia quien administra la organización).
 */
class SbomController extends ProjectBaseController
{
    public function index(Request $request, Project $project, Sbom $sbom): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $f = $request->validate(['asset_id' => ['nullable', 'integer'], 'license' => ['nullable', Rule::in(['todas', 'atencion', 'permitida', 'revisar', 'prohibida'])], 'q' => ['nullable', 'string', 'max:100']]);
        $assets = SecAsset::where('project_id', $project->id)->whereIn('id', SbomComponent::where('project_id', $project->id)->select('asset_id'))->orderBy('name')->get(['id', 'name', 'branch']);
        $asset = ! empty($f['asset_id']) ? $assets->firstWhere('id', $f['asset_id']) : $assets->first();
        if (! empty($f['asset_id']) && ! $asset) {
            return response()->json(['message' => 'Ese activo no es de este proyecto o no tiene inventario.'], 404);
        }
        $rows = collect();
        $total = 0;
        if ($asset) {
            $q = SbomComponent::where('asset_id', $asset->id);
            $total = (clone $q)->count();
            match ($f['license'] ?? 'todas') {
                'atencion' => $q->whereIn('license_status', ['revisar', 'prohibida']),
                'permitida', 'revisar', 'prohibida' => $q->where('license_status', $f['license']),
                default => null,
            };
            if (! empty($f['q'])) {
                $q->where('name', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], $f['q']).'%');
            }
            $vulns = Finding::where('asset_id', $asset->id)->whereIn('status', Finding::OPEN)->whereNotNull('package')->where('category', 'sca')->selectRaw('package, count(*) as n, max(case priority when \'critica\' then 4 when \'alta\' then 3 when \'media\' then 2 else 1 end) as worst')->groupBy('package')->get()->keyBy('package');
            $rows = $q->orderByRaw("case license_status when 'prohibida' then 0 when 'revisar' then 1 else 2 end")->orderBy('name')->limit(2000)->get()->map(fn (SbomComponent $c) => [
                'id' => $c->id, 'name' => $c->name, 'version' => $c->version, 'purl' => $c->purl, 'ecosystem' => $c->ecosystem, 'license' => $c->license, 'license_status' => $c->license_status,
                'vulns' => (int) ($vulns[$c->name]->n ?? 0), 'worst' => [4 => 'critica', 3 => 'alta', 2 => 'media', 1 => 'baja'][(int) ($vulns[$c->name]->worst ?? 0)] ?? null,
            ])->values();
        }
        $watch = Finding::where('project_id', $project->id)->where('engine', 'osv')->orderByDesc('id')->first();

        return response()->json(['data' => [
            'assets' => $assets,
            'asset' => $asset?->only(['id', 'name', 'branch']),
            'total' => $total,
            'rows' => $rows,
            'counts' => $asset ? SbomComponent::where('asset_id', $asset->id)->selectRaw('license_status, count(*) as n')->groupBy('license_status')->pluck('n', 'license_status') : (object) [],
            'changes' => $asset ? SbomChange::where('asset_id', $asset->id)->orderByDesc('id')->limit(50)->get(['change', 'name', 'from_version', 'to_version', 'created_at'])->map(fn ($c) => $c->only(['change', 'name', 'from_version', 'to_version']) + ['at' => $c->created_at?->toIso8601String()])->values() : [],
            'watch' => $watch ? ['finding_id' => $watch->id, 'title' => $watch->title, 'package' => $watch->package, 'version' => $watch->package_version, 'at' => $watch->first_seen_at?->toIso8601String(), 'others' => $watch->package ? Sbom::otherProjects((string) SbomComponent::where('asset_id', $watch->asset_id)->where('name', $watch->package)->value('purl'), $project->id) : 0] : null,
            'policy' => ['values' => $sbom->policy($project->org_id), 'groups' => collect(Licenses::GROUPS)->map(fn ($g, $k) => ['key' => $k, 'name' => $g[0], 'examples' => $g[1]])->values()],
            'can_edit_policy' => app(Access::class)->isOrgAdmin($request->user()) || in_array('settings_manage', app(Access::class)->orgPermissions($request->user()), true),
        ]]);
    }

    public function export(Request $request, Project $project, int $asset, string $format, Sbom $sbom, AuditLogger $audit): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        abort_unless(in_array($format, ['cyclonedx', 'spdx'], true), 404);
        $model = SecAsset::where('project_id', $project->id)->find($asset);
        if (! $model || ! SbomComponent::where('asset_id', $model->id)->exists()) {
            return response()->json(['message' => 'Ese activo no tiene inventario.'], 404);
        }
        $audit->record('sbom.export', 'Descargó el SBOM ('.($format === 'cyclonedx' ? 'CycloneDX' : 'SPDX').") de {$model->name} en {$project->key}", $model);
        $name = 'sbom-'.$project->key.'-'.$model->id.'-'.now()->format('Ymd').($format === 'cyclonedx' ? '.cdx.json' : '.spdx.json');

        return response()->json($sbom->export($model, $project, $format), 200, ['Content-Disposition' => 'attachment; filename="'.$name.'"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Política de licencias de la organización (S10-3): un estado por grupo; se reclasifica todo el inventario. */
    public function updatePolicy(Request $request, OrgSettings $settings, Sbom $sbom, OrgContext $context): JsonResponse
    {
        $data = $request->validate(collect(Licenses::DEFAULT_POLICY)->map(fn () => ['required', Rule::in(['permitida', 'revisar', 'prohibida'])])->all());
        $settings->put('licenses', $data, 'Cambió la política de licencias');
        $sbom->reclassify($context->orgId());

        return response()->json(['message' => 'Política guardada. Se revisó el inventario de todos los proyectos.']);
    }
}
