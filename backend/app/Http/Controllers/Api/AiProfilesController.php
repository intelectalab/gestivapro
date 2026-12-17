<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiEvalProfile;
use App\Models\AiReviewer;
use App\Models\AiVerification;
use App\Support\Ai\EvalProfiles;
use App\Support\Ai\Supervisor;
use App\Support\Ai\Verification;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S49 (IAJ-02) · Configuración › IA › Perfiles de evaluación: perfiles de la organización (tipo de análisis, IA principal,
 * otras IA, modo y enfoque), los dos de fábrica («Rápida» y «Auditoría», DT-21), la hora de fábrica de las corridas
 * programadas y el historial de corridas de cada perfil con su costo. Los editan el Administrador y los líderes de proyectos.
 */
class AiProfilesController extends Controller
{
    private const HISTORY = 15;

    public function __construct(private readonly EvalProfiles $profiles, private readonly Access $access, private readonly OrgSettings $settings, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeEdit($request);
        $this->profiles->ensureDefaults();
        $reviewers = AiReviewer::orderBy('id')->get();
        $runs = AiVerification::whereNotNull('profile_id')->with('project:id,key,name')->orderByDesc('id')->limit(500)->get()->groupBy('profile_id');
        try {
            $supervisor = Supervisor::provider('supervisor');
            $supervisorLabel = ['provider' => (string) $supervisor->provider, 'model' => (string) $supervisor->model];
        } catch (RuntimeException) {
            $supervisorLabel = null;
        }

        return response()->json(['data' => [
            'profiles' => AiEvalProfile::withCount('schedules')->orderByRaw("case preset when 'rapida' then 0 when 'auditoria' then 1 else 2 end")->orderBy('name')->get()
                ->map(fn (AiEvalProfile $p) => $this->row($p) + ['history' => collect($runs[$p->id] ?? [])->take(self::HISTORY)->map(fn (AiVerification $v) => [
                    'id' => $v->id, 'project' => $v->project?->only(['key', 'name']), 'status' => $v->status, 'at' => $v->created_at?->toIso8601String(),
                    'tokens' => (int) $v->tokens_used, 'usd' => EvalProfiles::realUsd($v), 'independent' => (bool) ($v->summary['independent'] ?? true),
                    'skipped' => array_column((array) ($v->summary['profile']['skipped'] ?? []), 'name'),
                ])->values()])->values(),
            'reviewers' => $reviewers->map(fn (AiReviewer $r) => $r->label() + ['ready' => $r->ready()])->values(),
            'supervisor' => $supervisorLabel,
            'kinds' => AiEvalProfile::KINDS,
            'max_reviewers' => AiReviewer::MAX_PER_RUN,
            'default_time' => $this->settings->get('ai_schedule')['time'],
            'can_set_time' => $this->access->can($request->user(), 'settings_manage'),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeEdit($request);
        $profile = new AiEvalProfile($this->validated($request) + ['updated_by' => $request->user()->id]);
        $profile->save();
        $this->audit->record('ai.profile', "Creó el perfil de evaluación «{$profile->name}»");

        return response()->json(['data' => $this->row($profile->loadCount('schedules')), 'message' => 'Perfil creado.'], 201);
    }

    public function update(Request $request, int $profile): JsonResponse
    {
        $this->authorizeEdit($request);
        $row = AiEvalProfile::findOrFail($profile);
        $row->fill($this->validated($request, $row) + ['updated_by' => $request->user()->id])->save();
        $this->audit->record('ai.profile', "Cambió el perfil de evaluación «{$row->name}»");

        return response()->json(['data' => $this->row($row->loadCount('schedules')), 'message' => 'Perfil guardado.']);
    }

    public function destroy(Request $request, int $profile): JsonResponse
    {
        $this->authorizeEdit($request);
        $row = AiEvalProfile::findOrFail($profile);
        if ($row->preset) {
            return response()->json(['message' => 'Los perfiles de fábrica no se borran: puedes editarlos.'], 422);
        }
        $row->delete();
        $this->audit->record('ai.profile', "Borró el perfil de evaluación «{$row->name}» y su programación en los proyectos");

        return response()->json(['message' => 'Perfil borrado.']);
    }

    /** Hora de fábrica de las corridas programadas (evaluacion_horario, hora de Lima). Solo el Administrador. */
    public function updateTime(Request $request): JsonResponse
    {
        if (! $this->access->can($request->user(), 'settings_manage')) {
            return response()->json(['message' => 'La hora de fábrica la cambia el Administrador.'], 403);
        }
        $data = $request->validate(['time' => ['required', 'date_format:H:i']], ['time.date_format' => 'Escribe la hora como 02:00.']);
        $this->settings->put('ai_schedule', ['time' => $data['time']], "Hora de fábrica de las evaluaciones programadas: {$data['time']}");

        return response()->json(['data' => ['default_time' => $data['time']], 'message' => 'Hora guardada. Vale para las programaciones nuevas.']);
    }

    private function authorizeEdit(Request $request): void
    {
        $user = $request->user();
        if (! $this->access->can($user, 'settings_manage') && ! $this->access->can($user, 'projects_create')) {
            abort(response()->json(['message' => 'Los perfiles de evaluación los definen el Administrador y los líderes de proyectos.'], 403));
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?AiEvalProfile $current = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80', Rule::unique('ai_eval_profiles', 'name')->where('org_id', $current?->org_id ?? app(OrgContext::class)->orgId())->ignore($current?->id)],
            'kind' => ['required', Rule::in(array_keys(AiEvalProfile::KINDS))],
            'main_reviewer_id' => ['nullable', 'integer'],
            'reviewer_ids' => ['nullable', 'array', 'max:'.AiReviewer::MAX_PER_RUN], 'reviewer_ids.*' => ['integer', 'distinct'],
            'mode' => ['required', Rule::in(['revision', 'paralelo'])],
            'ai_count' => ['nullable', 'integer', 'min:1', 'max:'.(AiReviewer::MAX_PER_RUN + 1)],
            'note' => ['nullable', 'string', 'max:'.Verification::MAX_NOTE],
        ], [
            'name.unique' => 'Ya hay un perfil con ese nombre.',
            'reviewer_ids.max' => 'Elige hasta '.AiReviewer::MAX_PER_RUN.' otras IA.',
        ]);
        $known = AiReviewer::pluck('id')->all();
        $main = $data['main_reviewer_id'] ?? null;
        if ($main !== null && ! in_array((int) $main, $known, true)) {
            abort(response()->json(['message' => 'Esa IA principal no existe.', 'errors' => ['main_reviewer_id' => ['Elige una IA de la lista.']]], 422));
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($data['reviewer_ids'] ?? [])), fn (int $id) => $id !== (int) $main));
        if (array_diff($ids, $known) !== []) {
            abort(response()->json(['message' => 'Alguna de las otras IA no existe.', 'errors' => ['reviewer_ids' => ['Elige IA de la lista.']]], 422));
        }

        return ['name' => trim($data['name']), 'kind' => $data['kind'], 'main_reviewer_id' => $main ? (int) $main : null, 'reviewer_ids' => $ids,
            'mode' => $ids === [] ? 'revision' : $data['mode'], 'ai_count' => $data['ai_count'] ?? null, 'note' => trim((string) ($data['note'] ?? '')) ?: null];
    }

    /** @return array<string, mixed> */
    private function row(AiEvalProfile $p): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'kind_label' => AiEvalProfile::KINDS[$p->kind] ?? $p->kind, 'main_reviewer_id' => $p->main_reviewer_id,
            'reviewer_ids' => array_values((array) $p->reviewer_ids), 'mode' => $p->mode, 'ai_count' => $p->ai_count, 'note' => $p->note, 'preset' => $p->preset,
            'projects' => (int) ($p->schedules_count ?? 0)];
    }
}
