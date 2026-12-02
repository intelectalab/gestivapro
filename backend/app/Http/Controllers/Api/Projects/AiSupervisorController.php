<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AiEvaluation;
use App\Models\AiObservation;
use App\Models\Delivery;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Membership;
use App\Models\Project;
use App\Models\QaTestCase;
use App\Models\TestImpactRule;
use App\Support\Ai\Supervisor;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\DeliveryGate;
use App\Support\Projects\IssueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S30 · Supervisor IA en el proyecto (SUP-02, SUP-03, PRU-03, PRU-04). Pedir la revisión y clasificar observaciones:
 * «Supervisor IA». Proponer casos y el mapa de suites: «Gestionar pruebas».
 */
class AiSupervisorController extends ProjectBaseController
{
    public function review(Request $request, Project $project, int $delivery, Supervisor $supervisor): JsonResponse
    {
        $this->authorizeChange($project, 'ai_supervisor');
        $model = Delivery::with('project')->where('project_id', $project->id)->findOrFail($delivery);
        try {
            $n = $supervisor->review($model, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "Revisión del supervisor lista: {$n} observaciones por verificar. Ninguna cambia el estado del expediente hasta que una persona la confirme."]);
    }

    public function observations(Project $project, int $delivery): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $model = Delivery::where('project_id', $project->id)->findOrFail($delivery);
        $evaluations = AiEvaluation::where('delivery_id', $model->id)->whereIn('usage', ['supervisor', Supervisor::CROSS_USAGE])->orderByDesc('id')->limit(20)->get();
        $obs = AiObservation::where('delivery_id', $model->id)->orderByRaw("case severity when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")->orderByDesc('id')->get();

        return response()->json(['data' => [
            'evaluations' => $evaluations->map(fn (AiEvaluation $e) => ['id' => $e->id, 'commit' => $e->head_sha ? substr($e->head_sha, 0, 7) : null, 'provider' => $e->provider, 'model' => $e->model, 'cross' => $e->usage === Supervisor::CROSS_USAGE, 'independent' => $e->independent, 'status' => $e->status, 'tokens' => $e->input_tokens + $e->output_tokens, 'error' => $e->error, 'at' => $e->created_at?->toIso8601String()])->values(),
            'observations' => $obs->map(fn (AiObservation $o) => $o->only(['id', 'kind', 'severity', 'certainty', 'requirement', 'file', 'line', 'evidence', 'reproduction', 'suggested_test', 'status', 'decision_note', 'issue_id', 'case_id']) + ['commit' => substr($o->head_sha, 0, 7), 'current' => $o->head_sha === $model->head_sha,
                // S42-3: quién lo encontró y qué votaron las otras IA.
                'found_by' => array_values(array_filter((array) $o->found_by, 'is_array')), 'opinions' => array_values(array_filter((array) $o->second_opinion, 'is_array')), 'consensus' => $o->consensus])->values(),
        ]]);
    }

    /** SUP-03: confirmar (con nota) o descartar (con motivo). Quien es autor del PR no descarta. */
    public function decide(Request $request, Project $project, int $observation, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'ai_supervisor');
        $obs = AiObservation::whereHas('evaluation', fn ($q) => $q->where('project_id', $project->id))->findOrFail($observation);
        $data = $request->validate(['action' => ['required', Rule::in(['confirmar', 'descartar'])], 'note' => ['required', 'string', 'min:5', 'max:2000']], ['note.required' => 'Escribe una nota o el motivo.']);
        $delivery = Delivery::find($obs->delivery_id);
        $login = strtolower((string) Membership::where('user_id', $request->user()->id)->value('github_login'));
        if ($data['action'] === 'descartar' && $login !== '' && in_array($login, array_map('strtolower', (array) $delivery?->author_logins), true)) {
            return response()->json(['message' => 'No puedes descartar observaciones de un PR del que eres autor.'], 403);
        }
        $obs->forceFill(['status' => $data['action'] === 'confirmar' ? 'confirmada' : 'descartada', 'decided_by' => $request->user()->id, 'decision_note' => $data['note']])->save();
        $audit->record('ai.observation', ($data['action'] === 'confirmar' ? 'Confirmó' : 'Descartó')." una observación del supervisor ({$obs->severity}) en {$project->key}", $obs, null, ['note' => $data['note']]);
        if ($delivery) {
            app(DeliveryGate::class)->evaluate($delivery, refresh: false);
        }

        return response()->json(['message' => $data['action'] === 'confirmar' ? 'Observación confirmada.' : 'Observación descartada.']);
    }

    /** SUP-03: convertir en incidencia o en caso de prueba (borrador). */
    public function convert(Request $request, Project $project, int $observation, string $to, IssueService $issues): JsonResponse
    {
        $this->authorizeChange($project, $to === 'caso' ? 'test_manage' : 'ai_supervisor');
        $obs = AiObservation::whereHas('evaluation', fn ($q) => $q->where('project_id', $project->id))->findOrFail($observation);
        if ($to === 'incidencia') {
            if ($obs->issue_id) {
                return response()->json(['message' => 'Esta observación ya tiene incidencia.'], 422);
            }
            $type = IssueType::where('key', 'bug')->first() ?? IssueType::orderBy('id')->firstOrFail();
            $issue = $issues->create($project, [
                'type_id' => $type->id,
                'title' => Str::limit('Supervisor IA: '.($obs->requirement ?: Str::limit((string) $obs->evidence, 80, '')), 200, ''),
                'description' => "Observación del supervisor IA ({$obs->severity}, certeza {$obs->certainty})".($obs->file ? " en {$obs->file}".($obs->line ? ":{$obs->line}" : '') : '').".\n\n**Evidencia:** {$obs->evidence}\n\n".($obs->reproduction ? "**Cómo comprobarlo:** {$obs->reproduction}\n\n" : '').($obs->suggested_test ? "**Prueba sugerida:** {$obs->suggested_test}" : ''),
                'priority' => in_array($obs->severity, ['critica', 'alta'], true) ? $obs->severity : 'media',
            ], $request->user());
            $obs->forceFill(['issue_id' => $issue->id])->save();

            return response()->json(['data' => ['number' => $issue->number], 'message' => "Incidencia {$project->key}-{$issue->number} creada."], 201);
        }
        $case = new QaTestCase(['project_id' => $project->id, 'title' => Str::limit('Comprobar: '.($obs->requirement ?: Str::limit((string) $obs->evidence, 80, '')), 250, ''), 'kind' => 'manual',
            'steps' => $obs->reproduction, 'expected' => $obs->suggested_test, 'status' => 'borrador', 'origin' => 'ia', 'created_by' => $request->user()->id]);
        $case->org_id = $project->org_id;
        $case->save();
        $obs->forceFill(['case_id' => $case->id])->save();

        return response()->json(['message' => 'Caso de prueba creado en borrador: cuenta cuando alguien con «Gestionar pruebas» lo apruebe.'], 201);
    }

    /** PRU-03: la IA propone casos para una incidencia; quedan en borrador. */
    public function propose(Request $request, Project $project, int $number, Supervisor $supervisor): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $issue = Issue::with('project')->where('project_id', $project->id)->where('number', $number)->firstOrFail();
        try {
            $n = $supervisor->proposeCases($issue, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "La IA propuso {$n} casos. Quedan en borrador hasta que los revises y apruebes."]);
    }

    /** PRU-04: mapa de rutas → módulo → suites, y la suite base. */
    public function impactMap(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');

        return response()->json(['data' => [
            'rules' => TestImpactRule::where('project_id', $project->id)->orderBy('module')->get(['id', 'path_glob', 'module', 'suites']),
            'base_suite' => DeliveryGate::settings($project->id)->base_suite,
            'can' => ['manage' => $this->projects->can($request->user(), $project, 'test_manage')],
        ]]);
    }

    public function storeRule(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $data = $request->validate(['path_glob' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-\.\/\*\?\[\]{},]+$/'], 'module' => ['required', 'string', 'max:120'], 'suites' => ['required', 'array', 'min:1', 'max:20'], 'suites.*' => ['string', 'max:120']],
            ['path_glob.regex' => 'Usa una ruta con comodines, por ejemplo app/Pagos/*']);
        $rule = new TestImpactRule($data + ['project_id' => $project->id]);
        $rule->org_id = $project->org_id;
        $rule->save();

        return response()->json(['data' => ['id' => $rule->id], 'message' => 'Regla del mapa agregada.'], 201);
    }

    public function destroyRule(Project $project, int $rule): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        TestImpactRule::where('project_id', $project->id)->findOrFail($rule)->delete();

        return response()->json(['message' => 'Regla quitada.']);
    }

    public function baseSuite(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $data = $request->validate(['base_suite' => ['nullable', 'string', 'max:120']]);
        $settings = DeliveryGate::settings($project->id);
        $settings->base_suite = $data['base_suite'] ?: null;
        $settings->org_id = $project->org_id;
        $settings->save();

        return response()->json(['message' => $settings->base_suite ? "Suite base: {$settings->base_suite}. Siempre debe correr." : 'Sin suite base.']);
    }
}
