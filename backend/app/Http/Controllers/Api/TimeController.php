<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Issue;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Projects\Activities;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Tiempo (S6-3): registro de horas a mano o con temporizador.
 *  - cada persona ve y registra las suyas (con «Registrar tiempo» en el proyecto);
 *  - el Líder (con «Administrar») ve las de su proyecto; el Administrador y el Área de revisión, todas;
 *  - cada uno corrige o borra sus horas hasta 7 días después; pasado ese plazo, solo quien administra el proyecto.
 * Todo cambio queda en la bitácora.
 */
class TimeController extends Controller
{
    public const EDIT_DAYS = 7;

    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $f = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'user_id' => ['nullable', 'integer'],
            'project' => ['nullable', 'string', 'max:10'],
            'scope' => ['nullable', 'in:mias,equipo'],
        ]);
        $from = isset($f['from']) ? Carbon::parse($f['from']) : today()->startOfWeek();
        $to = isset($f['to']) ? Carbon::parse($f['to']) : $from->copy()->endOfWeek();
        if ($from->diffInDays($to) > 93) {
            $to = $from->copy()->addDays(93);
        }

        $visible = $this->projects->visibleQuery($user)->get();
        $seeAll = $this->seesAll($user);
        $managed = $visible->filter(fn (Project $p) => $seeAll || $this->projects->can($user, $p, 'manage'))->pluck('id');
        $query = TimeEntry::with(['user:id,name', 'project:id,key,name', 'issue:id,project_id,number,title'])->whereBetween('worked_on', [$from->toDateString(), $to->toDateString()]);

        if (($f['scope'] ?? 'mias') === 'equipo' && $managed->isNotEmpty()) {
            $query->whereIn('project_id', $managed);
            if (! empty($f['user_id'])) {
                $query->where('user_id', $f['user_id']);
            }
        } else {
            $query->where('user_id', $user->id);
        }
        if (! empty($f['project'])) {
            $query->whereIn('project_id', $visible->where('key', strtoupper($f['project']))->pluck('id'));
        }
        $rows = $query->orderBy('worked_on')->orderBy('id')->limit(2000)->get();
        $timer = Timer::with('issue:id,project_id,number,title', 'issue.project:id,key')->where('user_id', $user->id)->first();

        return response()->json(['data' => [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'rows' => $rows->map(fn (TimeEntry $t) => [
                'id' => $t->id,
                'worked_on' => $t->worked_on->toDateString(),
                'user' => $t->user?->only(['id', 'name']),
                'project' => $t->project?->only(['key', 'name']),
                'issue' => $t->issue ? ['number' => $t->issue->number, 'key' => $t->project->key.'-'.$t->issue->number, 'title' => $t->issue->title] : null,
                'hours' => round($t->minutes / 60, 2),
                'note' => $t->note,
                'source' => $t->source,
                'can_edit' => $this->canEdit($user, $t),
            ])->values(),
            'total_hours' => round($rows->sum('minutes') / 60, 2),
            'projects' => $visible->filter(fn (Project $p) => $this->projects->can($user, $p, 'time_log'))->map(fn (Project $p) => ['key' => $p->key, 'name' => $p->name])->values(),
            'can_see_team' => $managed->isNotEmpty(),
            'timer' => $timer ? ['issue' => ['key' => $timer->issue->project->key.'-'.$timer->issue->number, 'title' => $timer->issue->title, 'project' => $timer->issue->project->key, 'number' => $timer->issue->number], 'started_at' => $timer->started_at->toIso8601String()] : null,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        [$project, $issue] = $this->target($request, $data['project'], $data['issue'] ?? null);
        if (Carbon::parse($data['worked_on'])->lt(today()->subDays(self::EDIT_DAYS)) && ! $this->projects->can($request->user(), $project, 'manage')) {
            return response()->json(['message' => 'Solo puedes registrar horas de los últimos 7 días. Para fechas anteriores pídeselo al líder del proyecto.', 'errors' => ['worked_on' => ['Máximo 7 días atrás.']]], 422);
        }
        $entry = TimeEntry::create(['project_id' => $project->id, 'issue_id' => $issue?->id, 'user_id' => $request->user()->id, 'worked_on' => $data['worked_on'], 'minutes' => (int) round($data['hours'] * 60), 'note' => $data['note'] ?? null, 'source' => 'manual']);
        $this->logged($project, $issue, $entry, 'Registró');

        return response()->json(['data' => ['id' => $entry->id], 'message' => 'Horas registradas.'], 201);
    }

    public function update(Request $request, int $entry): JsonResponse
    {
        $model = $this->find($request, $entry);
        $data = $this->validated($request, false);
        $before = ['fecha' => $model->worked_on->toDateString(), 'horas' => round($model->minutes / 60, 2), 'nota' => $model->note];
        $model->fill(array_filter(['worked_on' => $data['worked_on'] ?? null, 'note' => $data['note'] ?? null], fn ($v) => $v !== null));
        if (isset($data['hours'])) {
            $model->minutes = (int) round($data['hours'] * 60);
        }
        $model->save();
        $this->audit->record('time.update', "Corrigió horas de {$model->user->name} en {$model->project->key}", $model, $before, ['fecha' => $model->worked_on->toDateString(), 'horas' => round($model->minutes / 60, 2), 'nota' => $model->note]);

        return response()->json(['message' => 'Horas corregidas.']);
    }

    public function destroy(Request $request, int $entry): JsonResponse
    {
        $model = $this->find($request, $entry);
        $model->delete();
        $this->audit->record('time.delete', "Borró {$this->hours($model->minutes)} h de {$model->user->name} del {$model->worked_on->format('d/m')} en {$model->project->key}", $model);

        return response()->json(['message' => 'Registro borrado.']);
    }

    /** Temporizador: uno a la vez por persona; al detenerlo se registra lo trabajado (mínimo 1 minuto). */
    public function startTimer(Request $request): JsonResponse
    {
        $data = $request->validate(['project' => ['required', 'string', 'max:10'], 'issue' => ['required', 'integer']]);
        [$project, $issue] = $this->target($request, $data['project'], $data['issue']);
        $running = Timer::where('user_id', $request->user()->id)->first();
        if ($running) {
            $this->stop($request->user(), $running);
        }
        Timer::create(['user_id' => $request->user()->id, 'issue_id' => $issue->id, 'started_at' => now()]);

        return response()->json(['message' => "Temporizador en marcha para {$issue->key()}."]);
    }

    public function stopTimer(Request $request): JsonResponse
    {
        $timer = Timer::where('user_id', $request->user()->id)->first();
        if (! $timer) {
            return response()->json(['message' => 'No tienes un temporizador en marcha.'], 404);
        }
        $minutes = $this->stop($request->user(), $timer);

        return response()->json(['message' => $minutes > 0 ? "Se registraron {$this->hours($minutes)} h." : 'Temporizador detenido (menos de un minuto, no se registró).']);
    }

    private function stop(User $user, Timer $timer): int
    {
        $minutes = (int) min(12 * 60, floor($timer->started_at->diffInSeconds(now()) / 60));
        $issue = Issue::with('project')->find($timer->issue_id);
        $timer->delete();
        if ($minutes > 0 && $issue && ! $issue->project->isArchived() && $this->projects->can($user, $issue->project, 'time_log')) {
            $entry = TimeEntry::create(['project_id' => $issue->project_id, 'issue_id' => $issue->id, 'user_id' => $user->id, 'worked_on' => today()->toDateString(), 'minutes' => $minutes, 'note' => 'Temporizador', 'source' => 'temporizador']);
            $this->logged($issue->project, $issue, $entry, 'Registró con el temporizador');

            return $minutes;
        }

        return 0;
    }

    private function logged(Project $project, ?Issue $issue, TimeEntry $entry, string $verb): void
    {
        $issue?->setRelation('project', $project);
        Activities::log($project, $issue, 'time.log', "{$verb} {$this->hours($entry->minutes)} h".($issue ? " en {$issue->key()}" : ''));
    }

    private function find(Request $request, int $id): TimeEntry
    {
        $entry = TimeEntry::with('project', 'user:id,name')->find($id);
        $user = $request->user();
        if (! $entry || ! ($entry->user_id === $user->id || $this->seesAll($user) || $this->projects->can($user, $entry->project, 'manage'))) {
            abort(response()->json(['message' => 'No encontramos ese registro.'], 404));
        }
        if (! $this->canEdit($user, $entry)) {
            abort(response()->json(['message' => 'Pasaron más de 7 días: solo el líder del proyecto puede corregir estas horas.'], 403));
        }

        return $entry;
    }

    private function canEdit(User $user, TimeEntry $t): bool
    {
        if ($t->project?->isArchived()) {
            return false;
        }
        if ($this->projects->can($user, $t->project, 'manage')) {
            return true;
        }

        return $t->user_id === $user->id && $t->worked_on->gte(today()->subDays(self::EDIT_DAYS));
    }

    private function seesAll(User $user): bool
    {
        return $this->access->isOrgAdmin($user) || in_array('projects_all', $this->access->orgPermissions($user), true);
    }

    /** @return array{0: Project, 1: Issue|null} */
    private function target(Request $request, string $key, ?int $number): array
    {
        $project = $this->projects->visibleQuery($request->user())->where('key', strtoupper($key))->first();
        if (! $project) {
            abort(response()->json(['message' => 'No encontramos ese proyecto.'], 404));
        }
        if (! $this->projects->can($request->user(), $project, 'time_log') || $project->isArchived()) {
            abort(response()->json(['message' => 'No puedes registrar horas en este proyecto.'], 403));
        }
        $issue = $number ? Issue::where('project_id', $project->id)->where('number', $number)->first() : null;
        if ($number && ! $issue) {
            abort(response()->json(['message' => 'No encontramos esa incidencia en el proyecto.', 'errors' => ['issue' => ['No existe en el proyecto.']]], 422));
        }
        $issue?->setRelation('project', $project);

        return [$project, $issue];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'project' => [$creating ? 'required' : 'prohibited', 'string', 'max:10'],
            'issue' => [$creating ? 'nullable' : 'prohibited', 'integer'],
            'worked_on' => [$req, 'date_format:Y-m-d', 'before_or_equal:today'],
            'hours' => [$req, 'numeric', 'min:0.1', 'max:24'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['worked_on.before_or_equal' => 'No se registran horas de días futuros.', 'hours.max' => 'Máximo 24 horas por registro.']);
    }

    private function hours(int $minutes): string
    {
        return rtrim(rtrim(number_format($minutes / 60, 2, ',', ''), '0'), ',');
    }
}
