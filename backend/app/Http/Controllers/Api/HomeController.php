<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\Notice;
use App\Models\NoticePref;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
use App\Support\Auth\Access;
use App\Support\Delivery\Standard;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
            // S33 (UX-02): periodo, tendencia, «Requiere atención» y bloques que la persona ordena u oculta.
            'period' => $this->period($request, $user),
            'periods' => self::PERIODS,
            'trends' => $this->widget(fn () => $this->trends($request, $user, $visible, $secProjects)),
            'attention' => $this->widget(fn () => $this->attention($user, $visible, $secProjects)),
            'prefs' => ['order' => array_values(array_unique([...array_intersect($user->dashboard_prefs['order'] ?? [], self::WIDGETS), ...self::WIDGETS])), 'hidden' => array_values(array_intersect($user->dashboard_prefs['hidden'] ?? [], self::WIDGETS))],
        ]]);
    }

    /** Bloques del Dashboard (S33, UX-02), en el orden de fábrica. */
    public const WIDGETS = ['metrics', 'trends', 'attention', 'projects'];

    public const PERIODS = ['7' => '7 días', '30' => '30 días', '90' => '90 días', 'version' => 'Versión actual'];

    /** S33: guarda el orden, los bloques ocultos y el periodo elegido. */
    public function savePrefs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order' => ['sometimes', 'array', 'max:10'],
            'order.*' => [Rule::in(self::WIDGETS)],
            'hidden' => ['sometimes', 'array', 'max:10'],
            'hidden.*' => [Rule::in(self::WIDGETS)],
            'period' => ['sometimes', Rule::in(array_keys(self::PERIODS))],
        ]);
        $user = $request->user();
        $user->forceFill(['dashboard_prefs' => array_merge($user->dashboard_prefs ?? [], $data)])->save();

        return response()->json(['message' => 'Dashboard guardado.']);
    }

    /**
     * Un bloque que falla no rompe el resto: devuelve su error y los demás siguen (UX-02).
     *
     * @return array{ok: bool, data?: mixed, error?: string}
     */
    private function widget(callable $build): array
    {
        try {
            return ['ok' => true, 'data' => $build()];
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'error' => 'No pudimos calcular este bloque. Intenta de nuevo en un momento.'];
        }
    }

    private function period(Request $request, User $user): string
    {
        $p = (string) $request->query('periodo', $user->dashboard_prefs['period'] ?? '30');

        return isset(self::PERIODS[$p]) ? $p : '30';
    }

    /**
     * Rango del periodo y del periodo anterior de igual largo. «Versión actual»: desde que empezó la versión en curso más
     * próxima a liberarse (o los últimos 30 días si no hay).
     *
     * @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: string}
     */
    private function range(string $period, Collection $visible): array
    {
        $to = now();
        $label = self::PERIODS[$period];
        if ($period === 'version') {
            $v = Version::whereIn('project_id', $visible->pluck('id'))->where('status', 'en_curso')->orderBy('release_on')->first();
            $from = Carbon::parse($v?->created_at ?? now()->subDays(30))->startOfDay();
            $label = $v ? "Versión {$v->name}" : 'Últimos 30 días (no hay versión en curso)';
        } else {
            $from = now()->subDays((int) $period)->startOfDay();
        }
        $length = max(1, (int) $from->diffInDays($to, true));

        return [$from, $to, $from->copy()->subDays($length), $label];
    }

    /**
     * Indicadores del periodo con tendencia contra el anterior; cada uno con su definición y su lista.
     *
     * @return array<string, mixed>
     */
    private function trends(Request $request, User $user, Collection $visible, Collection $secProjects): array
    {
        [$from, $to, $prevFrom, $label] = $this->range($this->period($request, $user), $visible);
        $ids = $visible->pluck('id');
        $sec = $secProjects->pluck('id');
        $count = fn (string $kind, Carbon $a, Carbon $b): int => match ($kind) {
            'done' => Issue::whereIn('project_id', $ids)->whereBetween('resolved_at', [$a, $b])->count(),
            'created' => Issue::whereIn('project_id', $ids)->whereBetween('created_at', [$a, $b])->count(),
            'fixed' => Finding::whereIn('project_id', $sec)->whereBetween('fixed_at', [$a, $b])->count(),
            'new_findings' => Finding::whereIn('project_id', $sec)->whereBetween('first_seen_at', [$a, $b])->count(),
            'merged' => Delivery::whereIn('project_id', $ids)->whereBetween('merged_at', [$a, $b])->count(),
        };
        $items = [
            ['key' => 'done', 'label' => 'Incidencias terminadas', 'good' => 'up', 'link' => '/mi-trabajo', 'how' => 'Incidencias que pasaron a un estado terminado dentro del periodo, en los proyectos que ves.'],
            ['key' => 'created', 'label' => 'Incidencias nuevas', 'good' => null, 'link' => '/mi-trabajo', 'how' => 'Incidencias creadas dentro del periodo, en los proyectos que ves.'],
            ['key' => 'merged', 'label' => 'Pull requests fusionados', 'good' => 'up', 'link' => '/entregas', 'how' => 'Expedientes de entrega cuyo pull request se fusionó dentro del periodo.'],
        ];
        if ($secProjects->isNotEmpty()) {
            $items[] = ['key' => 'fixed', 'label' => 'Hallazgos corregidos', 'good' => 'up', 'link' => '/entregas', 'how' => 'Hallazgos de seguridad que se dieron por corregidos dentro del periodo (proyectos donde ves seguridad).'];
            $items[] = ['key' => 'new_findings', 'label' => 'Hallazgos nuevos', 'good' => 'down', 'link' => '/entregas', 'how' => 'Hallazgos de seguridad vistos por primera vez dentro del periodo (proyectos donde ves seguridad).'];
        }

        return [
            'label' => $label,
            'from' => $from->toDateString(),
            'items' => array_map(function (array $i) use ($count, $from, $to, $prevFrom) {
                $now = $count($i['key'], $from, $to);
                $before = $count($i['key'], $prevFrom, $from);

                return $i + ['value' => $now, 'previous' => $before, 'delta' => $now - $before];
            }, $items),
        ];
    }

    /**
     * «Requiere atención»: lo vencido, lo bloqueado y los hallazgos críticos, cada uno con su acción.
     *
     * @return array<string, mixed>
     */
    private function attention(User $user, Collection $visible, Collection $secProjects): array
    {
        $keys = $visible->pluck('key', 'id');
        $open = fn ($q) => $q->where('category', '!=', 'terminado');
        $mineFirst = 'case when assignee_id = '.((int) $user->id).' then 0 else 1 end';
        $overdue = Issue::whereIn('project_id', $visible->pluck('id'))->whereHas('status', $open)->whereDate('due_on', '<', today())
            ->orderByRaw($mineFirst)->orderBy('due_on')->limit(6)->get();
        $blocked = Issue::whereIn('project_id', $visible->pluck('id'))->whereHas('status', $open)
            ->whereIn('id', IssueDependency::whereIn('blocker_id', Issue::whereHas('status', $open)->select('id'))->select('blocked_id'))
            ->orderByRaw($mineFirst)->limit(6)->get();
        $critical = $secProjects->isEmpty() ? collect() : Finding::whereIn('project_id', $secProjects->pluck('id'))->whereIn('status', Finding::OPEN)->where('priority', 'critica')->orderBy('due_on')->limit(6)->get();
        $issue = fn (Issue $i, string $why, string $action) => ['kind' => 'incidencia', 'title' => "{$keys[$i->project_id]}-{$i->number} {$i->title}", 'why' => $why, 'action' => $action, 'link' => "/proyectos/{$keys[$i->project_id]}/incidencias/{$i->number}", 'mine' => $i->assignee_id === $user->id];

        return [
            'overdue' => $overdue->map(fn (Issue $i) => $issue($i, 'Venció el '.$i->due_on->format('d/m'), 'Cambiar la fecha o terminarla'))->values(),
            'blocked' => $blocked->map(fn (Issue $i) => $issue($i, 'Bloqueada por otra incidencia abierta', 'Ver qué la bloquea'))->values(),
            'critical' => $critical->map(fn (Finding $f) => ['kind' => 'hallazgo', 'title' => $f->title, 'why' => $f->due_on ? 'Plazo: '.$f->due_on->format('d/m') : 'Hallazgo crítico', 'action' => 'Revisar y asignar', 'link' => "/proyectos/{$keys[$f->project_id]}/seguridad/hallazgos/{$f->id}", 'mine' => $f->assignee_id === $user->id])->values(),
        ];
    }

    /** S28 · Entregas (ENT-01): los expedientes de todos los proyectos que la persona ve con «Ver código». */
    public function deliveries(Request $request): JsonResponse
    {
        $user = $request->user();
        $projects = $this->projects->visibleQuery($user)->get(['id', 'key', 'name', 'status', 'visibility', 'org_id'])
            ->filter(fn (Project $p) => $this->projects->can($user, $p, 'code_view'))->keyBy('id');
        $state = $request->query('estado');
        $rows = Delivery::whereIn('project_id', $projects->keys()->all() ?: [0])
            ->when(is_string($state) && isset(Delivery::STATES[$state]), fn ($q) => $q->where('state', $state))
            ->when($request->boolean('sin_aprobacion'), fn ($q) => $q->where('merged_without_approval', true))
            ->orderByDesc('updated_at')->limit(300)->get();

        return response()->json(['data' => [
            'deliveries' => $rows->map(fn (Delivery $d) => [
                'id' => $d->id, 'label' => $d->label(), 'title' => $d->title, 'project' => $projects[$d->project_id]->only(['key', 'name']),
                'state' => $d->state, 'state_label' => Delivery::STATES[$d->state] ?? $d->state, 'gate' => $d->gate,
                'head' => $d->head_sha ? substr($d->head_sha, 0, 7) : null, 'merged_without_approval' => $d->merged_without_approval, 'updated_at' => $d->updated_at?->toIso8601String(),
            ])->values(),
            'states' => Delivery::STATES,
            'counts' => ['abiertos' => $rows->whereNotIn('state', Delivery::FINAL)->count(), 'correccion' => $rows->where('state', 'correccion')->count(), 'aprobacion' => $rows->where('state', 'aprobacion')->count(), 'sin_aprobacion' => $rows->where('merged_without_approval', true)->count()],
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
