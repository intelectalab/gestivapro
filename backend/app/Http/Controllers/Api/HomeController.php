<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Notice;
use App\Models\NoticePref;
use App\Models\Project;
use App\Models\Version;
use App\Support\Auth\Access;
use App\Support\Delivery\Standard;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Pantallas de la organización de S5:
 *  - Inicio (dashboard mínimo por rol, S5-11): 4 números y el avance de cada proyecto con su semáforo;
 *  - Semáforo de entregas (S5-8): qué proyectos pueden pasar a Producción y qué entregas vienen;
 *  - Avisos (S5-10): campana, marcar leídos y preferencias de correo.
 * Todo se limita a los proyectos que la persona ve (y, para seguridad, donde tiene «Ver seguridad»).
 */
class HomeController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access, private readonly Standard $standard) {}

    public function home(Request $request): JsonResponse
    {
        $user = $request->user();
        $visible = $this->projects->visibleQuery($user)->where('status', '!=', 'archivado')->orderBy('name')->get();
        $secProjects = $visible->filter(fn (Project $p) => $this->projects->can($user, $p, 'sec_view'));
        $lights = $this->lights($secProjects->where('apply_delivery_standard', true));

        $myIssues = Issue::whereIn('project_id', $visible->pluck('id'))->where('assignee_id', $user->id)
            ->whereHas('status', fn ($q) => $q->where('category', '!=', 'terminado'))->count();
        $overdue = Finding::whereIn('project_id', $secProjects->pluck('id'))->whereIn('status', Finding::OPEN)->whereDate('due_on', '<', today())->count();
        $upcoming = Version::whereIn('project_id', $visible->pluck('id'))->whereIn('status', ['en_curso', 'planificada'])->whereBetween('release_on', [today()->toDateString(), today()->addDays(14)->toDateString()])->count();

        $progress = Issue::whereIn('issues.project_id', $visible->pluck('id'))->join('workflow_states', 'workflow_states.id', '=', 'issues.status_id')
            ->selectRaw("issues.project_id, count(*) as total, sum(case when workflow_states.category = 'terminado' then 1 else 0 end) as done")
            ->whereNull('issues.deleted_at')->groupBy('issues.project_id')->get()->keyBy('project_id');

        return response()->json(['data' => [
            'metrics' => [
                ['key' => 'my_issues', 'value' => $myIssues, 'label' => 'Mis incidencias abiertas', 'link' => '/mi-trabajo'],
                ['key' => 'overdue', 'value' => $overdue, 'label' => 'Hallazgos con plazo vencido', 'link' => $secProjects->count() === 1 ? "/proyectos/{$secProjects->first()->key}/seguridad/hallazgos?sla=vencidos" : '/entregas'],
                ['key' => 'upcoming', 'value' => $upcoming, 'label' => 'Entregas en los próximos 14 días', 'link' => '/entregas'],
                ['key' => 'red', 'value' => collect($lights)->where('light', 'rojo')->count(), 'label' => 'Proyectos en rojo', 'link' => '/entregas'],
            ],
            'projects' => $visible->take(12)->map(fn (Project $p) => [
                'key' => $p->key,
                'name' => $p->name,
                'pct' => ($t = (int) ($progress[$p->id]->total ?? 0)) > 0 ? (int) round(100 * (int) $progress[$p->id]->done / $t) : 0,
                'light' => $lights[$p->id]['light'] ?? null,
            ])->values(),
            'show_security' => $secProjects->isNotEmpty(),
        ]]);
    }

    public function semaphore(Request $request): JsonResponse
    {
        $user = $request->user();
        $projects = $this->projects->visibleQuery($user)->where('status', '!=', 'archivado')->where('apply_delivery_standard', true)->with('lead:id,name')->orderBy('name')->get()
            ->filter(fn (Project $p) => $this->projects->can($user, $p, 'sec_view'));
        $lights = $this->lights($projects);
        $weekEnd = today()->endOfWeek()->toDateString();

        $rows = $projects->map(function (Project $p) use ($lights, $weekEnd) {
            $e = $lights[$p->id];

            return [
                'key' => $p->key,
                'name' => $p->name,
                'kind' => $p->category === 'cliente' ? ($p->client_name ? "Cliente · {$p->client_name}" : 'Cliente') : ($p->category === 'generico' ? 'Producto' : 'Interno'),
                'light' => $e['light'],
                'version' => $e['version']['name'] ?? null,
                'date' => $e['version']['release_on'] ?? null,
                'this_week' => isset($e['version']['release_on']) && $e['version']['release_on'] >= today()->toDateString() && $e['version']['release_on'] <= $weekEnd,
                'pending' => $e['blockers']->values(),
                'pass_count' => $e['pass_count'],
                'findings' => $e['blocking_count'],
                'owner' => $p->lead?->name,
                'forced' => $e['override'] !== null,
            ];
        })->sortBy(fn ($r) => [['rojo' => 0, 'ambar' => 1, 'verde' => 2][$r['light']], $r['date'] ?? '9999'])->values();

        return response()->json(['data' => [
            'rows' => $rows,
            'counts' => ['rojo' => $rows->where('light', 'rojo')->count(), 'ambar' => $rows->where('light', 'ambar')->count(), 'verde' => $rows->where('light', 'verde')->count(), 'this_week' => $rows->where('this_week', true)->count()],
            'warn_days' => app(OrgSettings::class)->get('delivery')['warn_days'],
        ]]);
    }

    public function notices(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['unread' => ['nullable', 'boolean'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $query = Notice::where('user_id', $user->id)->orderByDesc('id');
        if (! empty($data['unread'])) {
            $query->whereNull('read_at');
        }

        return response()->json(['data' => [
            'rows' => $query->limit($data['limit'] ?? 50)->get()->map(fn (Notice $n) => ['id' => $n->id, 'kind' => $n->kind, 'title' => $n->title, 'link' => $n->link, 'urgent' => $n->urgent, 'read' => $n->read_at !== null, 'at' => $n->created_at->toIso8601String()])->values(),
            'unread' => Notice::where('user_id', $user->id)->whereNull('read_at')->count(),
        ]]);
    }

    public function readNotice(Request $request, int $notice): JsonResponse
    {
        $updated = Notice::where('user_id', $request->user()->id)->where('id', $notice)->update(['read_at' => now()]);

        return $updated ? response()->json(['message' => 'Leído.']) : response()->json(['message' => 'No encontramos ese aviso.'], 404);
    }

    public function readAllNotices(Request $request): JsonResponse
    {
        Notice::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'Todos los avisos quedaron leídos.']);
    }

    public function noticePrefs(Request $request): JsonResponse
    {
        $off = NoticePref::where('user_id', $request->user()->id)->value('email_off') ?? [];

        return response()->json(['data' => collect(Notifier::KINDS)->map(fn ($k, $key) => ['kind' => $key, 'label' => $k[0], 'can_mute' => $k[1], 'email' => ! $k[1] || ! in_array($key, $off, true)])->values()]);
    }

    public function updateNoticePrefs(Request $request): JsonResponse
    {
        $mutable = array_keys(array_filter(Notifier::KINDS, fn ($k) => $k[1]));
        $data = $request->validate(['email_off' => ['present', 'array'], 'email_off.*' => [Rule::in($mutable)]], ['email_off.*.in' => 'Los avisos de seguridad de tu cuenta no se pueden apagar.']);
        $pref = NoticePref::firstOrNew(['user_id' => $request->user()->id]);
        $pref->email_off = array_values(array_unique($data['email_off']));
        $pref->save();

        return response()->json(['message' => 'Preferencias guardadas.']);
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return array<int, array<string, mixed>>
     */
    private function lights(Collection $projects): array
    {
        return $projects->mapWithKeys(fn (Project $p) => [$p->id => $this->standard->evaluate($p)])->all();
    }
}
