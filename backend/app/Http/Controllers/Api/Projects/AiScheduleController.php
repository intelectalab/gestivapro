<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AiEvalProfile;
use App\Models\AiEvalSchedule;
use App\Models\Project;
use App\Support\Ai\EvalProfiles;
use App\Support\Audit\AuditLogger;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S49 (IAJ-02) · Programación de los perfiles de evaluación en un proyecto: a mano, cada día o una vez por semana (hora de
 * Lima; de fábrica a las 02:00) y «Correr ahora». Muestra qué IA se saltan en este proyecto por ser la del programador.
 * La ve quien ve el código; la cambia quien administra el proyecto.
 */
class AiScheduleController extends ProjectBaseController
{
    public function __construct(ProjectAccess $projects, private readonly EvalProfiles $profiles, private readonly OrgSettings $settings, private readonly AuditLogger $audit)
    {
        parent::__construct($projects);
    }

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $this->profiles->ensureDefaults();
        $schedules = AiEvalSchedule::where('project_id', $project->id)->get()->keyBy('profile_id');
        $default = $this->settings->get('ai_schedule')['time'];
        $rows = AiEvalProfile::orderByRaw("case preset when 'rapida' then 0 when 'auditoria' then 1 else 2 end")->orderBy('name')->get()
            ->map(function (AiEvalProfile $p) use ($project, $schedules, $default) {
                $s = $schedules[$p->id] ?? null;
                try {
                    [, $scope] = $this->profiles->scopeFor($p, $project);
                    $preview = ['skipped' => $scope['profile']['skipped'], 'short' => $scope['profile']['short'], 'problem' => null];
                } catch (RuntimeException $e) {
                    $preview = ['skipped' => [], 'short' => false, 'problem' => $e->getMessage()];
                }

                return ['profile' => ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'kind_label' => AiEvalProfile::KINDS[$p->kind] ?? $p->kind, 'mode' => $p->mode, 'preset' => $p->preset],
                    'frequency' => $s?->frequency ?? 'manual', 'weekday' => $s?->weekday, 'time' => $s?->time ?? $default,
                    'next_run_at' => $s?->next_run_at?->toIso8601String(), 'last_run_at' => $s?->last_run_at?->toIso8601String(),
                    'last_status' => $s?->last_status, 'last_message' => $s?->last_message, 'last_verification_id' => $s?->last_verification_id] + $preview;
            })->values();

        return response()->json(['data' => ['rows' => $rows, 'can_edit' => $this->projects->can($request->user(), $project, 'manage') && ! $project->isArchived(),
            'paused' => $project->status === 'pausado', 'timezone' => AiEvalSchedule::TIMEZONE]]);
    }

    public function update(Request $request, Project $project, int $profile): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $row = AiEvalProfile::findOrFail($profile);
        $data = $request->validate([
            'frequency' => ['required', Rule::in(AiEvalSchedule::FREQUENCIES)],
            'weekday' => ['nullable', 'required_if:frequency,semanal', 'integer', 'between:1,7'],
            'time' => ['nullable', 'date_format:H:i'],
        ], ['weekday.required_if' => 'Elige el día de la semana.', 'time.date_format' => 'Escribe la hora como 02:00.']);
        $schedule = AiEvalSchedule::firstOrNew(['project_id' => $project->id, 'profile_id' => $row->id]);
        $schedule->fill(['frequency' => $data['frequency'], 'weekday' => $data['frequency'] === 'semanal' ? (int) $data['weekday'] : null,
            'time' => $data['time'] ?? ($schedule->time ?: $this->settings->get('ai_schedule')['time']), 'updated_by' => $request->user()->id]);
        $schedule->next_run_at = EvalProfiles::nextRun($schedule);
        $schedule->save();
        $when = match ($schedule->frequency) {
            'manual' => 'a mano',
            'diaria' => "cada día a las {$schedule->time}",
            default => 'cada '.['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'][$schedule->weekday]." a las {$schedule->time}",
        };
        $this->audit->record('ai.schedule', "Programó «{$row->name}» en {$project->key}: {$when}");

        return response()->json(['data' => ['next_run_at' => $schedule->next_run_at?->toIso8601String()], 'message' => "«{$row->name}» corre {$when}".($schedule->frequency === 'manual' ? '.' : ' (hora de Lima).')]);
    }

    public function run(Request $request, Project $project, int $profile): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $row = AiEvalProfile::findOrFail($profile);
        $schedule = AiEvalSchedule::firstOrCreate(['project_id' => $project->id, 'profile_id' => $row->id],
            ['frequency' => 'manual', 'time' => $this->settings->get('ai_schedule')['time'], 'updated_by' => $request->user()->id]);
        $schedule->setRelation('profile', $row)->setRelation('project', $project);
        try {
            $run = $this->profiles->run($schedule, $request->user(), false);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit->record('ai.schedule', "Corrió a mano «{$row->name}» en {$project->key}");

        return response()->json(['data' => ['id' => $run->id, 'kind' => $run->kind], 'message' => "«{$row->name}» en curso: la ves en Verificación con IA."], 201);
    }
}
