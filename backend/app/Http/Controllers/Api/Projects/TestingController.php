<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AcceptanceCriterion;
use App\Models\Issue;
use App\Models\Project;
use App\Models\QaTestCase;
use App\Models\TestResult;
use App\Models\TestRun;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * S29 · Proyecto › Pruebas (PRU-01, PRU-02): casos de prueba ligados a criterios, ejecuciones del CI y su
 * clasificación, y la justificación manual de un criterio sin caso. Ver: «Ver código». Cambiar: «Gestionar pruebas».
 */
class TestingController extends ProjectBaseController
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $cases = QaTestCase::with(['issue:id,number,title', 'criterion:id,text'])->where('project_id', $project->id)->orderByDesc('id')->limit(500)->get();
        $runs = TestRun::where('project_id', $project->id)->orderByDesc('id')->limit(30)->get();

        return response()->json(['data' => [
            'cases' => $cases->map(fn (QaTestCase $c) => $this->caseRow($c, $project))->values(),
            'runs' => $runs->map(fn (TestRun $r) => ['id' => $r->id, 'source' => $r->source, 'suite' => $r->suite, 'environment' => $r->environment, 'commit' => $r->commit_sha ? substr($r->commit_sha, 0, 7) : null, 'totals' => $r->totals, 'delivery_id' => $r->delivery_id, 'at' => $r->created_at?->toIso8601String()])->values(),
            'can' => ['manage' => $this->projects->can($request->user(), $project, 'test_manage') && ! $project->isArchived()],
        ]]);
    }

    public function run(Project $project, int $run): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $model = TestRun::where('project_id', $project->id)->findOrFail($run);
        $results = TestResult::where('run_id', $model->id)->orderByRaw("case status when 'fail' then 0 when 'error' then 1 when 'skipped' then 2 else 3 end")->orderBy('name')->limit(2000)->get();

        return response()->json(['data' => [
            'run' => ['id' => $model->id, 'suite' => $model->suite, 'environment' => $model->environment, 'commit' => $model->commit_sha, 'tested' => $model->tested_sha, 'totals' => $model->totals, 'source' => $model->source],
            'results' => $results->map(fn (TestResult $r) => $r->only(['id', 'name', 'status', 'classification', 'retried_pass', 'message', 'duration_ms', 'case_id']) + ['has_evidence' => $r->evidence_path !== null])->values(),
        ]]);
    }

    public function store(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $data = $this->validated($request, true);
        [$issueId, $criterionId] = $this->target($project, $data);
        $case = new QaTestCase(['project_id' => $project->id, 'issue_id' => $issueId, 'criterion_id' => $criterionId, 'title' => trim($data['title']), 'kind' => $data['kind'],
            'match_name' => $data['kind'] === 'automatica' ? trim((string) $data['match_name']) : null, 'steps' => $data['steps'] ?? null, 'expected' => $data['expected'] ?? null,
            'status' => 'aprobado', 'origin' => 'manual', 'created_by' => $request->user()->id, 'approved_by' => $request->user()->id]);
        $case->org_id = $project->org_id;
        $case->save();
        $audit->record('tests.case', "Creó el caso de prueba «{$case->title}» en {$project->key}", $case);

        return response()->json(['data' => ['id' => $case->id], 'message' => 'Caso de prueba creado.'], 201);
    }

    public function update(Request $request, Project $project, int $case): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $model = QaTestCase::where('project_id', $project->id)->findOrFail($case);
        $data = $this->validated($request, false) + ['kind' => $model->kind];
        [$issueId, $criterionId] = array_key_exists('issue_number', $data) ? $this->target($project, $data) : [$model->issue_id, $data['criterion_id'] ?? $model->criterion_id];
        $model->fill(array_filter(['title' => isset($data['title']) ? trim($data['title']) : null, 'steps' => $data['steps'] ?? null, 'expected' => $data['expected'] ?? null,
            'match_name' => $data['match_name'] ?? null], fn ($v) => $v !== null) + ['issue_id' => $issueId, 'criterion_id' => $criterionId])->save();

        return response()->json(['message' => 'Caso de prueba guardado.']);
    }

    public function destroy(Project $project, int $case): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        QaTestCase::where('project_id', $project->id)->findOrFail($case)->delete();

        return response()->json(['message' => 'Caso de prueba eliminado (sus resultados anteriores se conservan).']);
    }

    /** S30 (PRU-03): una propuesta de la IA solo cuenta después de que una persona la aprueba. */
    public function approve(Request $request, Project $project, int $case, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $model = QaTestCase::where('project_id', $project->id)->findOrFail($case);
        $model->forceFill(['status' => 'aprobado', 'approved_by' => $request->user()->id])->save();
        $audit->record('tests.case_approve', "Aprobó el caso de prueba «{$model->title}» ({$model->origin}) en {$project->key}", $model);

        return response()->json(['message' => 'Caso aprobado: ahora cuenta para la cobertura.']);
    }

    /** Un fallo es de producto, de entorno o inestable (RN-180). Nunca se borra. */
    public function classify(Request $request, Project $project, int $result, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $model = TestResult::whereHas('run', fn ($q) => $q->where('project_id', $project->id))->findOrFail($result);
        $data = $request->validate(['classification' => ['required', Rule::in(['producto', 'entorno', 'inestable'])]]);
        if (! in_array($model->status, ['fail', 'error'], true)) {
            return response()->json(['message' => 'Solo se clasifica una prueba que falló.'], 422);
        }
        $before = $model->classification;
        $model->forceFill(['classification' => $data['classification'], 'classified_by' => $request->user()->id])->save();
        $audit->record('tests.classify', "Clasificó el fallo de «{$model->name}» como {$data['classification']} en {$project->key}", $model, ['classification' => $before], ['classification' => $data['classification']]);

        return response()->json(['message' => 'Fallo clasificado como '.$data['classification'].'.']);
    }

    /** Criterios de una incidencia con sus casos (PRU-02). */
    public function criteria(Project $project, int $number): JsonResponse
    {
        $this->authorizeProject($project, 'code_view');
        $issue = Issue::where('project_id', $project->id)->where('number', $number)->firstOrFail();
        $criteria = AcceptanceCriterion::where('issue_id', $issue->id)->orderBy('position')->get();
        $cases = QaTestCase::where('project_id', $project->id)->whereIn('criterion_id', $criteria->pluck('id')->all() ?: [0])->get()->groupBy('criterion_id');

        return response()->json(['data' => ['criteria' => $criteria->map(fn (AcceptanceCriterion $c) => [
            'id' => $c->id, 'text' => $c->text, 'done' => $c->done, 'manual_note' => $c->manual_note, 'manual_at' => $c->manual_at?->toIso8601String(),
            'cases' => ($cases[$c->id] ?? collect())->map(fn (QaTestCase $t) => $t->only(['id', 'title', 'kind', 'status']))->values(),
        ])->values()]]);
    }

    /** Un criterio sin caso necesita la justificación de su verificación manual: quién, cómo y con qué evidencia. */
    public function manualCriterion(Request $request, Project $project, int $criterion, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'test_manage');
        $model = AcceptanceCriterion::whereHas('issue', fn ($q) => $q->where('project_id', $project->id))->findOrFail($criterion);
        $data = $request->validate(['note' => ['nullable', 'string', 'min:20', 'max:2000']], ['note.min' => 'Cuenta quién lo verificó, cómo y con qué evidencia (al menos 20 caracteres).']);
        $model->forceFill(['manual_note' => $data['note'] ?? null, 'manual_by' => ($data['note'] ?? null) ? $request->user()->id : null, 'manual_at' => ($data['note'] ?? null) ? now() : null])->save();
        $audit->record('tests.criterion_manual', ($data['note'] ?? null ? 'Justificó' : 'Quitó la justificación de').' la verificación manual de un criterio en '.$project->key, $model, null, ['note' => $data['note'] ?? null]);

        return response()->json(['message' => ($data['note'] ?? null) ? 'Justificación guardada: el criterio cuenta como cubierto.' : 'Justificación quitada.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'issue_number' => [$creating ? 'nullable' : 'sometimes', 'nullable', 'integer', 'min:1'],
            'criterion_id' => ['nullable', 'integer'],
            'title' => [$req, 'string', 'min:3', 'max:255'],
            'kind' => [$creating ? 'required' : 'prohibited', Rule::in(['automatica', 'manual'])],
            'match_name' => ['nullable', 'string', 'max:500', Rule::requiredIf(fn () => $request->input('kind') === 'automatica')],
            'steps' => ['nullable', 'string', 'max:5000'],
            'expected' => ['nullable', 'string', 'max:2000'],
        ], ['match_name.required' => 'Un caso automático necesita su nombre en el JUnit (clase::nombre).']);
    }

    /** @return array{0: int|null, 1: int|null} */
    private function target(Project $project, array $data): array
    {
        $issue = ! empty($data['issue_number']) ? Issue::where('project_id', $project->id)->where('number', (int) $data['issue_number'])->first() : null;
        if (! empty($data['issue_number']) && ! $issue) {
            abort(response()->json(['message' => 'No existe esa incidencia en el proyecto.', 'errors' => ['issue_number' => ['No existe en el proyecto.']]], 422));
        }
        $criterion = ! empty($data['criterion_id']) ? AcceptanceCriterion::where('issue_id', $issue?->id ?? 0)->find((int) $data['criterion_id']) : null;
        if (! empty($data['criterion_id']) && ! $criterion) {
            abort(response()->json(['message' => 'Ese criterio no es de la incidencia elegida.', 'errors' => ['criterion_id' => ['No es de la incidencia.']]], 422));
        }

        return [$issue?->id, $criterion?->id];
    }

    /** @return array<string, mixed> */
    private function caseRow(QaTestCase $c, Project $project): array
    {
        return [
            'id' => $c->id, 'title' => $c->title, 'kind' => $c->kind, 'match_name' => $c->match_name, 'status' => $c->status, 'origin' => $c->origin,
            'steps' => $c->steps, 'expected' => $c->expected,
            'issue' => $c->issue ? ['number' => $c->issue->number, 'key' => $project->key.'-'.$c->issue->number, 'title' => $c->issue->title] : null,
            'criterion' => $c->criterion ? ['id' => $c->criterion->id, 'text' => $c->criterion->text] : null,
        ];
    }
}
