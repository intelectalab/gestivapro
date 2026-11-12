<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DefectOccurrence;
use App\Models\DefectPattern;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\OrgRule;
use App\Models\Project;
use App\Models\User;
use App\Support\Auth\Access;
use App\Support\Defects\Defects;
use App\Support\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S34b · Errores recurrentes (kit 1.8, LEC-01 a LEC-03). La biblioteca es de la organización y nunca se ve desde otra
 * (RN-210). La ve y la gestiona quien tiene «Errores recurrentes» (defect_manage) en algún proyecto o administra la
 * organización. Las cifras por persona, solo con ese permiso. Registrar desde un origen pide el permiso en ese proyecto.
 */
class DefectController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access) {}

    public function index(Request $request, Defects $defects): JsonResponse
    {
        $user = $request->user();
        $this->authorizeLibrary($user);
        $counts = DefectOccurrence::selectRaw('pattern_id, count(*) as n, max(detected_at) as last')->groupBy('pattern_id')->get()->keyBy('pattern_id');
        $rules = OrgRule::orderBy('rule_id')->orderByDesc('version')->get()->groupBy('rule_id');

        return response()->json(['data' => [
            'patterns' => DefectPattern::orderByDesc('id')->limit(500)->get()->map(fn (DefectPattern $p) => $this->patternRow($p) + ['occurrences' => (int) ($counts[$p->id]->n ?? 0), 'last_seen' => $counts[$p->id]->last ?? null])->values(),
            'rules' => $rules->map(fn ($versions) => ['current' => $this->ruleRow($versions->first()), 'active_version' => $versions->firstWhere('status', 'activa')?->version, 'versions' => $versions->count()])->values(),
            'recurrence' => $defects->recurrence(true),
            'projects' => $this->managedProjects($user)->map(fn (Project $p) => ['key' => $p->key, 'name' => $p->name])->values(),
            'languages' => array_keys(Defects::LANGUAGES),
        ]]);
    }

    public function store(Request $request, Defects $defects): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate($this->rules(true) + [
            'project' => ['required', 'string', 'max:20'],
            'kind' => ['required', Rule::in(Defects::SOURCES)],
            'source_id' => ['nullable', 'integer'],
        ]);
        $project = $this->managedProjects($user)->firstWhere('key', strtoupper($data['project']));
        if (! $project) {
            return response()->json(['message' => 'Necesitas «Errores recurrentes» en ese proyecto.'], 403);
        }
        try {
            $pattern = $defects->create($project, $data['kind'], $data['source_id'] ?? null, $data, $user);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Defecto registrado en la biblioteca (borrador hasta que alguien lo cure).', 'data' => $this->patternRow($pattern)], 201);
    }

    public function update(Request $request, int $pattern): JsonResponse
    {
        $this->authorizeLibrary($request->user());
        $p = DefectPattern::findOrFail($pattern);
        $p->update($request->validate($this->rules(false)));

        return response()->json(['message' => 'Defecto guardado.', 'data' => $this->patternRow($p)]);
    }

    /** RN-210: una persona revisa el defecto antes de pasarlo a «curado» (sin datos de clientes ni código sensible). */
    public function curate(Request $request, int $pattern): JsonResponse
    {
        $this->authorizeLibrary($request->user());
        $p = DefectPattern::findOrFail($pattern);
        $p->forceFill(['status' => 'curada', 'curated_by' => $request->user()->id, 'curated_at' => now()])->save();

        return response()->json(['message' => 'Defecto curado: ya forma parte de la biblioteca de la organización.']);
    }

    /** LEC-03: registra a mano que el patrón volvió a aparecer (desde un hallazgo o una incidencia). */
    public function occurrence(Request $request, int $pattern): JsonResponse
    {
        $user = $request->user();
        $this->authorizeLibrary($user);
        $p = DefectPattern::findOrFail($pattern);
        $data = $request->validate(['project' => ['required', 'string', 'max:20'], 'finding_id' => ['nullable', 'integer'], 'issue_number' => ['nullable', 'integer']]);
        $project = $this->managedProjects($user)->firstWhere('key', strtoupper($data['project']));
        if (! $project) {
            return response()->json(['message' => 'Necesitas «Errores recurrentes» en ese proyecto.'], 403);
        }
        $finding = isset($data['finding_id']) ? Finding::where('project_id', $project->id)->find($data['finding_id']) : null;
        $issue = isset($data['issue_number']) ? Issue::where('project_id', $project->id)->where('number', $data['issue_number'])->first() : null;
        if (! $finding && ! $issue) {
            return response()->json(['message' => 'Indica el hallazgo o la incidencia donde volvió a aparecer.'], 422);
        }
        DefectOccurrence::firstOrCreate(['pattern_id' => $p->id, 'finding_id' => $finding?->id, 'issue_id' => $issue?->id], ['project_id' => $project->id, 'user_id' => $finding?->assignee_id ?? $issue?->assignee_id, 'technology' => $p->technology, 'detected_at' => now()]);

        return response()->json(['message' => 'Aparición registrada.'], 201);
    }

    /** LEC-02: regla nueva o versión nueva de una existente. Se prueba sola en el runner de código antes de poder activarse. */
    public function storeRule(Request $request, Defects $defects): JsonResponse
    {
        $this->authorizeLibrary($request->user());
        $data = $request->validate([
            'previous_id' => ['nullable', 'integer'],
            'pattern_id' => ['nullable', 'integer'],
            'language' => ['required', Rule::in(array_keys(Defects::LANGUAGES))],
            'body' => ['required', 'string', 'max:20000'],
            'positive' => ['required', 'array', 'min:1', 'max:10'],
            'positive.*' => ['string', 'max:5000'],
            'negative' => ['required', 'array', 'min:1', 'max:10'],
            'negative.*' => ['string', 'max:5000'],
        ]);
        $previous = isset($data['previous_id']) ? OrgRule::find($data['previous_id']) : null;
        $pattern = isset($data['pattern_id']) ? DefectPattern::find($data['pattern_id']) : null;
        try {
            $rule = $defects->saveRule($previous, $pattern, $data['language'], $data['body'], $data['positive'], $data['negative'], $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "Regla {$rule->rule_id} v{$rule->version} guardada: el runner de código prueba sus casos.", 'data' => $this->ruleRow($rule)], 201);
    }

    public function showRule(Request $request, int $rule): JsonResponse
    {
        $this->authorizeLibrary($request->user());
        $r = OrgRule::findOrFail($rule);

        return response()->json(['data' => $this->ruleRow($r) + ['body' => $r->body, 'positive' => $r->positive_cases, 'negative' => $r->negative_cases]]);
    }

    public function ruleAction(Request $request, int $rule, Defects $defects): JsonResponse
    {
        $this->authorizeLibrary($request->user());
        $r = OrgRule::findOrFail($rule);
        $data = $request->validate(['action' => ['required', Rule::in(['aprobar', 'retirar', 'probar'])]]);
        try {
            match ($data['action']) {
                'aprobar' => $defects->approve($r, $request->user()),
                'retirar' => $r->forceFill(['status' => 'retirada'])->save(),
                'probar' => $r->forceFill(['test_status' => 'en_prueba', 'test_detail' => null])->save(),
            };
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => ['aprobar' => 'Regla activa: el runner la usa en los próximos escaneos de la organización.', 'retirar' => 'Regla retirada.', 'probar' => 'La regla vuelve a probarse en el runner.'][$data['action']]]);
    }

    private function authorizeLibrary(User $user): void
    {
        if (! $this->access->isOrgAdmin($user) && $this->managedProjects($user)->isEmpty()) {
            abort(response()->json(['message' => 'Necesitas el permiso «Errores recurrentes» en algún proyecto.'], 403));
        }
    }

    /** @return Collection<int, Project> */
    private function managedProjects(User $user)
    {
        return $this->projects->visibleQuery($user)->orderBy('name')->get()->filter(fn (Project $p) => $this->projects->can($user, $p, 'defect_manage'))->values();
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$req, 'string', 'min:4', 'max:255'],
            'root_cause' => [$req, 'string', 'min:4', 'max:4000'],
            'pattern' => [$req, 'string', 'min:4', 'max:4000'],
            'technology' => ['nullable', 'string', 'max:60'],
            'impact' => [$creating ? 'required' : 'sometimes', Rule::in(Defects::IMPACTS)],
            'fix' => ['nullable', 'string', 'max:4000'],
            'regression_test' => ['nullable', 'string', 'max:4000'],
            'lesson' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, mixed> */
    private function patternRow(DefectPattern $p): array
    {
        return $p->only(['id', 'title', 'root_cause', 'pattern', 'technology', 'impact', 'fix', 'regression_test', 'lesson', 'source_kind', 'source_id', 'status']) + ['created_at' => $p->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function ruleRow(OrgRule $r): array
    {
        return ['id' => $r->id, 'rule_id' => $r->rule_id, 'version' => $r->version, 'language' => $r->language, 'pattern_id' => $r->pattern_id, 'status' => $r->status, 'test_status' => $r->test_status, 'test_detail' => $r->test_detail, 'tested_at' => $r->tested_at?->toIso8601String()];
    }
}
