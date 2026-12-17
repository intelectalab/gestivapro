<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\AiSettingsController as Settings;
use App\Http\Controllers\Controller;
use App\Models\AiReviewer;
use App\Support\Ai\Providers;
use App\Support\Ai\ReviewerRules;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

/**
 * S39-1 · Configuración › IA › IA revisoras (solo quien administra la organización). Mismas reglas que los usos de S30:
 * dirección https pública (local solo en instalaciones dedicadas), clave cifrada que nunca se devuelve, política de datos
 * aceptada para usarla y, si cambia el proveedor o la dirección, hay que volver a pegar la clave.
 */
class AiReviewersController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly ReviewerRules $rules) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => [
            'reviewers' => AiReviewer::orderBy('id')->get()->map(fn (AiReviewer $r) => $this->row($r))->values(),
            'providers' => Providers::labels(),
            'catalog' => Providers::forScreens(),
            'max_per_run' => AiReviewer::MAX_PER_RUN,
            'allow_local' => (bool) config('services.ai.allow_local'),
            'max' => AiReviewer::MAX,
            // D-OIA-1 a D-OIA-3: lo que elige el Administrador y el tope fijo.
            'rules' => $this->rules->get(),
            'hard_max' => ReviewerRules::HARD_MAX,
        ]]);
    }

    /** D-OIA-1 a D-OIA-3 · Mínimo y máximo por análisis, otras IA marcadas de fábrica y máximo en el supervisor de pull requests. */
    public function updateRules(Request $request): JsonResponse
    {
        $hard = ReviewerRules::HARD_MAX;
        $data = $request->validate([
            'min_per_run' => ['required', 'integer', 'min:0', 'max:'.$hard],
            'max_per_run' => ['required', 'integer', 'min:1', 'max:'.$hard, 'gte:min_per_run'],
            'defaults' => ['present', 'array', 'max:'.$hard], 'defaults.*' => ['integer', 'min:1', 'distinct'],
            'max_per_pr' => ['required', 'integer', 'min:1', 'max:'.$hard],
        ], [
            'max_per_run.gte' => 'El máximo no puede ser menor que el mínimo.',
            'max_per_run.max' => "El máximo por análisis es {$hard}.",
            'min_per_run.max' => "El mínimo por análisis es como mucho {$hard}.",
            'max_per_pr.max' => "En el supervisor de pull requests se usan hasta {$hard} otras IA.",
        ]);
        $defaults = array_values(array_map('intval', $data['defaults']));
        if (count($defaults) > $data['max_per_run']) {
            return response()->json(['message' => "Marcaste {$this->count(count($defaults))} de fábrica y el máximo por análisis es {$data['max_per_run']}.", 'errors' => ['defaults' => ['Marca menos o sube el máximo.']]], 422);
        }
        if (AiReviewer::whereIn('id', $defaults ?: [0])->count() !== count($defaults)) {
            return response()->json(['message' => 'Alguna de las otras IA marcadas ya no existe.', 'errors' => ['defaults' => ['Revisa las marcadas.']]], 422);
        }
        $inPr = count(Settings::supervisorCross()['reviewers']);
        if ($inPr > $data['max_per_pr']) {
            return response()->json(['message' => "El supervisor de pull requests ya usa {$this->count($inPr)}: quita algunas allí antes de bajar el máximo a {$data['max_per_pr']}.", 'errors' => ['max_per_pr' => ['Quita IA del supervisor primero.']]], 422);
        }
        $this->rules->put(['min_per_run' => (int) $data['min_per_run'], 'max_per_run' => (int) $data['max_per_run'], 'defaults' => $defaults, 'max_per_pr' => (int) $data['max_per_pr']]);

        return response()->json(['message' => 'Guardado: cada análisis usa de '.$data['min_per_run'].' a '.$data['max_per_run'].' otras IA.']);
    }

    private function count(int $n): string
    {
        return $n === 1 ? '1 otra IA' : "{$n} otras IA";
    }

    public function store(Request $request): JsonResponse
    {
        if (AiReviewer::count() >= AiReviewer::MAX) {
            return response()->json(['message' => 'Se pueden registrar hasta '.AiReviewer::MAX.' otras IA.'], 422);
        }

        return $this->save($request, new AiReviewer, 201);
    }

    public function update(Request $request, int $reviewer): JsonResponse
    {
        return $this->save($request, AiReviewer::findOrFail($reviewer), 200);
    }

    public function destroy(int $reviewer): JsonResponse
    {
        $row = AiReviewer::findOrFail($reviewer);
        $row->delete();
        $this->audit->record('settings.ai_reviewer', "Borró la otra IA «{$row->name}»", null, $row->only(['name', 'provider', 'model']), null);

        return response()->json(['message' => 'IA borrada.']);
    }

    private function save(Request $request, AiReviewer $row, int $status): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'provider' => ['required', Rule::in(Providers::keys())],
            'price_in' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'price_out' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'model' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'is_local' => ['sometimes', 'boolean'],
            'api_key' => ['nullable', 'string', 'min:10', 'max:500'],
            'retention_note' => ['nullable', 'string', 'max:255'],
            'enabled' => ['required', 'boolean'],
            'accept_policy' => ['sometimes', 'boolean'],
        ], ['model.regex' => 'El modelo solo lleva letras, números, punto, guion, dos puntos y barra.']);
        $compatible = $data['provider'] === 'compatible';
        $local = $compatible && (bool) ($data['is_local'] ?? false);
        $baseUrl = $compatible ? ($data['base_url'] ?? null) : null;
        if ($local && ! config('services.ai.allow_local')) {
            return response()->json(['message' => 'Los proveedores locales solo se permiten en instalaciones dedicadas.', 'errors' => ['is_local' => ['No disponible en este servidor.']]], 422);
        }
        if ($compatible && ! $baseUrl) {
            return response()->json(['message' => 'Un proveedor compatible necesita su dirección.', 'errors' => ['base_url' => ['Escribe la dirección.']]], 422);
        }
        if (! $local && $baseUrl && ! str_starts_with($baseUrl, 'https://')) {
            return response()->json(['message' => 'La dirección debe empezar con https://.', 'errors' => ['base_url' => ['Debe ser https://']]], 422);
        }
        if ($row->exists && $row->api_key_encrypted && empty($data['api_key']) && ($data['provider'] !== $row->provider || $baseUrl !== ($row->base_url ?: null))) {
            return response()->json(['message' => 'Cambiaste el proveedor o la dirección: vuelve a pegar la clave de API.', 'errors' => ['api_key' => ['Vuelve a pegar la clave.']]], 422);
        }
        $key = ! empty($data['api_key']) ? Crypt::encryptString($data['api_key']) : $row->api_key_encrypted;
        if ($data['enabled'] && ! $key && ! $local) {
            return response()->json(['message' => 'Para activarla pega la clave de API.', 'errors' => ['api_key' => ['Pega la clave.']]], 422);
        }
        if ($data['enabled'] && ! $row->policy_accepted_at && empty($data['accept_policy'])) {
            return response()->json(['message' => 'Esta IA recibe código y hallazgos: acepta la política de datos para activarla.', 'errors' => ['accept_policy' => ['Acepta la política de datos.']]], 422);
        }
        $before = $row->exists ? $row->only(['name', 'provider', 'model', 'base_url', 'is_local', 'enabled']) : null;
        $row->fill(['name' => $data['name'], 'provider' => $data['provider'], 'model' => $data['model'], 'base_url' => $baseUrl, 'is_local' => $local,
            'api_key_encrypted' => $key, 'enabled' => (bool) $data['enabled'], 'retention_note' => $data['retention_note'] ?? $row->retention_note, 'role' => 'revisora'] + Settings::prices($data));
        if (! empty($data['accept_policy'])) {
            $row->forceFill(['policy_accepted_at' => now(), 'policy_accepted_by' => $request->user()->id]);
        }
        $row->save();
        $this->audit->record('settings.ai_reviewer', ($before ? 'Cambió' : 'Agregó')." la otra IA «{$row->name}» ({$row->provider} · {$row->model})", null, $before, $row->only(['name', 'provider', 'model', 'base_url', 'is_local', 'enabled']));

        return response()->json(['message' => 'Guardada. La clave quedó cifrada y no se vuelve a mostrar.'], $status);
    }

    /** @return array<string, mixed> */
    private function row(AiReviewer $r): array
    {
        return [
            'id' => $r->id, 'name' => $r->name, 'provider' => $r->provider, 'model' => $r->model, 'base_url' => $r->base_url, 'is_local' => (bool) $r->is_local,
            'has_key' => (bool) $r->api_key_encrypted, 'retention_note' => $r->retention_note, 'enabled' => (bool) $r->enabled,
            'policy_accepted_at' => $r->policy_accepted_at?->toIso8601String(), 'ready' => $r->ready(),
            'price_in' => $r->price_in !== null ? (float) $r->price_in : null, 'price_out' => $r->price_out !== null ? (float) $r->price_out : null,
        ];
    }
}
