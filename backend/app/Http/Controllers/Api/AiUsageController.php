<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiEvaluation;
use App\Models\Project;
use App\Support\Ai\AiBudget;
use App\Support\Ai\Providers;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * S48 (IAJ-03, RN-235) · Configuración › IA › Consumo: tokens y dólares estimados del mes por proyecto y por IA, y el tope
 * propio de cada proyecto (vacío = sin tope propio; nunca pasa el de la organización). Solo el Administrador.
 */
class AiUsageController extends Controller
{
    public function __construct(private readonly AiBudget $budget, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['mes' => ['nullable', 'date_format:Y-m']]);
        $month = isset($data['mes']) ? Carbon::createFromFormat('Y-m-d', $data['mes'].'-01')->startOfMonth() : now()->startOfMonth();
        $rows = AiEvaluation::where('created_at', '>=', $month)->where('created_at', '<', $month->copy()->addMonth())
            ->selectRaw('project_id, provider, model, sum(input_tokens) as input, sum(output_tokens) as output, count(*) as calls, '
                // D-GRA-3: las consultas en modo económico costaron la mitad.
                .'sum(case when economic then input_tokens * 0.5 else input_tokens end) as paid_input, sum(case when economic then output_tokens * 0.5 else output_tokens end) as paid_output')
            ->groupBy('project_id', 'provider', 'model')->get();
        $projects = Project::orderBy('name')->get(['id', 'key', 'name', 'ai_monthly_tokens']);
        $byProject = [];
        foreach ($rows as $r) {
            $price = Providers::price((string) $r->provider, $r->model);
            $usd = $price ? round(((float) $r->paid_input * $price[0] + (float) $r->paid_output * $price[1]) / 1_000_000, 2) : null;
            $key = $r->project_id ?? 0;
            $byProject[$key] ??= ['tokens' => 0, 'usd' => 0.0, 'priced' => true, 'by_ai' => []];
            $byProject[$key]['tokens'] += (int) $r->input + (int) $r->output;
            $usd === null ? $byProject[$key]['priced'] = false : $byProject[$key]['usd'] += $usd;
            $byProject[$key]['by_ai'][] = ['provider' => (string) $r->provider, 'label' => Providers::LIST[$r->provider]['label'] ?? (string) $r->provider, 'model' => $r->model, 'tokens' => (int) $r->input + (int) $r->output, 'calls' => (int) $r->calls, 'usd' => $usd];
        }
        $list = $projects->map(fn (Project $p) => ['id' => $p->id, 'key' => $p->key, 'name' => $p->name, 'cap' => $p->ai_monthly_tokens] + $this->row($byProject[$p->id] ?? null))
            ->sortByDesc('tokens')->values()->all();
        if (isset($byProject[0])) {
            $list[] = ['id' => null, 'key' => null, 'name' => 'Sin proyecto (chat, ayuda y otras consultas)', 'cap' => null] + $this->row($byProject[0]);
        }

        return response()->json(['data' => [
            'month' => $month->format('Y-m'), 'org_cap' => $this->budget->cap(),
            'total' => ['tokens' => array_sum(array_column($list, 'tokens')), 'usd' => round(array_sum(array_map(fn ($r) => $r['usd'] ?? 0, $list)), 2)],
            'projects' => $list,
        ]]);
    }

    public function updateCap(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate(['monthly_tokens' => ['present', 'nullable', 'integer', 'min:1000', 'max:1000000000']], ['monthly_tokens.min' => 'El tope mínimo es 1 000 tokens; déjalo vacío para no tener tope propio.']);
        $orgCap = $this->budget->cap();
        if ($data['monthly_tokens'] !== null && $orgCap > 0 && $data['monthly_tokens'] > $orgCap) {
            return response()->json(['message' => 'El tope del proyecto no puede pasar el de la organización ('.number_format($orgCap, 0, ',', '.').' tokens).', 'errors' => ['monthly_tokens' => ['Pasa el tope de la organización.']]], 422);
        }
        $before = $project->ai_monthly_tokens;
        $project->forceFill(['ai_monthly_tokens' => $data['monthly_tokens']])->save();
        $this->audit->record('ai.project_cap', "Cambió el tope mensual de IA de {$project->key}: ".($data['monthly_tokens'] === null ? 'sin tope propio' : number_format($data['monthly_tokens'], 0, ',', '.').' tokens'), $project, ['monthly_tokens' => $before], ['monthly_tokens' => $data['monthly_tokens']]);

        return response()->json(['message' => $data['monthly_tokens'] === null ? "{$project->key} queda sin tope propio (usa el de la organización)." : "Tope de {$project->key} guardado: al 80 % se avisa a su líder y al 100 % se detienen sus análisis."]);
    }

    /** @param  array<string, mixed>|null  $r @return array<string, mixed> */
    private function row(?array $r): array
    {
        return ['tokens' => $r['tokens'] ?? 0, 'usd' => $r ? ($r['priced'] ? round($r['usd'], 2) : ($r['usd'] > 0 ? round($r['usd'], 2) : null)) : 0.0, 'by_ai' => $r['by_ai'] ?? []];
    }
}
