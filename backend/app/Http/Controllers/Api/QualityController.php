<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiObservation;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\GateException;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectControl;
use App\Models\QaTestCase;
use App\Models\ScanJob;
use App\Models\TestResult;
use App\Support\Auth\Access;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * S31 · Centro de calidad (CAL-01, RN-220) e indicadores de calidad del desarrollo (QA-04). Cada bandeja aparece
 * según los permisos de la persona en los proyectos que ve; toda cifra lleva a su lista.
 */
class QualityController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $visible = $this->projects->visibleQuery($user)->where('status', '!=', 'archivado')->get(['id', 'key', 'name', 'status', 'visibility', 'org_id', 'lead_id'])->keyBy('id');
        $with = fn (string $perm) => $visible->filter(fn (Project $p) => $this->projects->can($user, $p, $perm));
        $codeIds = $with('code_view')->keys();
        $name = fn ($id) => $visible[$id]?->only(['key', 'name']);
        $trays = [];

        $isDirector = $this->access->isOrgAdmin($user) || in_array('delivery_lead_all', $this->access->orgPermissions($user), true);
        if ($isDirector) {
            $deliveries = Delivery::whereIn('project_id', $codeIds->all() ?: [0])->get(['id', 'project_id', 'pr_number', 'head_sha', 'title', 'state', 'gate', 'merged_without_approval', 'updated_at']);
            $trays['director'] = [
                'risky_projects' => $deliveries->where('gate', 'fail')->whereNotIn('state', Delivery::FINAL)->groupBy('project_id')->map(fn ($g, $pid) => ['project' => $name($pid), 'failing' => $g->count()])->values(),
                'merged_unapproved' => $deliveries->where('merged_without_approval', true)->take(20)->map(fn ($d) => ['id' => $d->id, 'label' => $d->label(), 'project' => $name($d->project_id)])->values(),
                'exceptions_due' => GateException::whereIn('project_id', $codeIds->all() ?: [0])->where('status', 'vigente')->whereDate('expires_on', '<=', today()->addDays(7))->get(['id', 'project_id', 'control', 'expires_on'])
                    ->map(fn ($e) => ['control' => $e->control, 'expires_on' => $e->expires_on->toDateString(), 'project' => $name($e->project_id)])->values(),
                'supervisor_precision' => $this->precision(),
            ];
        }

        $qaIds = $with('test_manage')->keys();
        if ($qaIds->isNotEmpty()) {
            $trays['qa'] = [
                'in_qa' => $this->deliveryList($qaIds, 'qa', $name),
                'unclassified' => TestResult::whereIn('status', ['fail', 'error'])->whereNull('classification')->whereHas('run', fn ($q) => $q->whereIn('project_id', $qaIds)->where('created_at', '>=', now()->subDays(30)))->count(),
                'draft_cases' => QaTestCase::whereIn('project_id', $qaIds)->where('status', 'borrador')->count(),
            ];
        }

        $secIds = $with('pentest_prep')->keys();
        if ($secIds->isNotEmpty()) {
            $trays['seguridad'] = [
                'in_security' => $this->deliveryList($secIds, 'seguridad', $name),
                'serious_findings' => Finding::whereIn('project_id', $secIds)->whereIn('status', Finding::OPEN)->whereIn('priority', ['critica', 'alta'])->selectRaw('project_id, priority, count(*) as n')->groupBy('project_id', 'priority')->get()
                    ->groupBy('project_id')->map(fn ($g, $pid) => ['project' => $name($pid), 'critica' => (int) ($g->firstWhere('priority', 'critica')->n ?? 0), 'alta' => (int) ($g->firstWhere('priority', 'alta')->n ?? 0)])->values(),
                'not_evaluated' => ProjectControl::whereIn('project_id', $secIds)->where('applicable', true)->get(['project_id', 'result', 'expires_on', 'applicable'])->filter(fn ($r) => $r->currentResult() === 'no_evaluado')->groupBy('project_id')->map(fn ($g, $pid) => ['project' => $name($pid), 'count' => $g->count()])->values(),
                'running_scans' => ScanJob::whereIn('project_id', $secIds)->where('status', 'corriendo')->with('asset:id,name')->get(['id', 'project_id', 'asset_id', 'zap_mode', 'started_at'])
                    ->map(fn ($j) => ['id' => $j->id, 'asset' => $j->asset?->name, 'active' => $j->zap_mode === 'activo', 'project' => $name($j->project_id)])->values(),
            ];
        }

        $login = strtolower((string) Membership::where('user_id', $user->id)->value('github_login'));
        $mine = $login !== '' ? Delivery::whereIn('project_id', $codeIds->all() ?: [0])->whereNotIn('state', Delivery::FINAL)->get()->filter(fn ($d) => in_array($login, array_map('strtolower', (array) $d->author_logins), true)) : collect();
        $trays['programador'] = [
            'my_corrections' => $mine->where('state', 'correccion')->map(fn ($d) => ['id' => $d->id, 'label' => $d->label(), 'title' => $d->title, 'project' => $name($d->project_id)])->values(),
            'my_observations' => AiObservation::whereIn('delivery_id', $mine->pluck('id')->all() ?: [0])->where('status', 'por_verificar')->count(),
            'my_findings' => Finding::whereIn('project_id', $visible->keys()->all() ?: [0])->where('assignee_id', $user->id)->whereIn('status', Finding::OPEN)->count(),
            'github_login' => $login !== '',
        ];

        return response()->json(['data' => ['trays' => $trays, 'indicators' => $this->indicators($codeIds)]]);
    }

    /** QA-04: defectos escapados a Producción, reaperturas y entregas fusionadas sin aprobación (últimos 90 días). */
    private function indicators(Collection $projectIds): array
    {
        $since = now()->subDays(90);
        $bugType = IssueType::where('key', 'bug')->pluck('id');
        $bugs = Issue::whereIn('project_id', $projectIds->all() ?: [0])->whereIn('type_id', $bugType->all() ?: [0])->where('created_at', '>=', $since)->pluck('id');
        $escaped = Issue::whereIn('id', $bugs->all() ?: [0])->whereHas('labels', fn ($q) => $q->where('name', 'defecto-produccion'))->count();
        $deliveries = Delivery::whereIn('project_id', $projectIds->all() ?: [0])->where('updated_at', '>=', $since)->get(['state', 'merged_without_approval']);
        $merged = $deliveries->whereIn('state', ['fusionado', 'liberado']);

        return [
            'escaped_defects' => $escaped,
            'bugs' => $bugs->count(),
            'escape_rate' => $bugs->count() ? (int) round(100 * $escaped / $bugs->count()) : null,
            'reopened_findings' => (int) Finding::whereIn('project_id', $projectIds->all() ?: [0])->where('updated_at', '>=', $since)->sum('reopened_count'),
            'merged' => $merged->count(),
            'merged_unapproved' => $merged->where('merged_without_approval', true)->count(),
        ];
    }

    private function deliveryList(Collection $projectIds, string $state, callable $name): Collection
    {
        return Delivery::whereIn('project_id', $projectIds)->where('state', $state)->orderBy('updated_at')->limit(30)->get(['id', 'project_id', 'pr_number', 'head_sha', 'title'])
            ->map(fn ($d) => ['id' => $d->id, 'label' => $d->label(), 'title' => $d->title, 'project' => $name($d->project_id)])->values();
    }

    private function precision(): ?int
    {
        $rows = AiObservation::whereIn('status', ['confirmada', 'descartada'])->where('updated_at', '>=', now()->subDays(90))->pluck('status');

        return $rows->isEmpty() ? null : (int) round(100 * $rows->filter(fn ($s) => $s === 'confirmada')->count() / $rows->count());
    }
}
