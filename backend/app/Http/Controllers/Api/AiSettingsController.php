<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiEvaluation;
use App\Models\AiObservation;
use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Support\Ai\AiBudget;
use App\Support\Ai\AiClient;
use App\Support\Ai\CrossReview;
use App\Support\Ai\Providers;
use App\Support\Ai\ReviewerRules;
use App\Support\Audit\AuditLogger;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * S30 · Configuración › IA (SUP-01): un proveedor por uso (asistente, supervisor, pruebas), la política de datos que
 * acepta un administrador, el tope mensual de tokens y la precisión del supervisor (confirmadas ÷ confirmadas + descartadas).
 * S42: catálogo de proveedores y modelos con su precio, «Probar conexión» y las otras IA del supervisor de pull requests.
 */
class AiSettingsController extends Controller
{
    public function __construct(private readonly OrgContext $context, private readonly AuditLogger $audit) {}

    public function index(AiBudget $budget): JsonResponse
    {
        $rows = AiProvider::all()->keyBy('usage');
        $precision = AiObservation::join('ai_evaluations', 'ai_evaluations.id', '=', 'ai_observations.evaluation_id')
            ->whereIn('ai_observations.status', ['confirmada', 'descartada'])->where('ai_observations.updated_at', '>=', now()->subDays(90))
            ->selectRaw('ai_evaluations.provider, ai_evaluations.model, sum(case when ai_observations.status = \'confirmada\' then 1 else 0 end) as confirmed, count(*) as decided')
            ->groupBy('ai_evaluations.provider', 'ai_evaluations.model')->get();

        return response()->json(['data' => [
            'usages' => collect(AiProvider::USAGES)->map(fn ($label, $usage) => ['usage' => $usage, 'label' => $label] + $this->row($rows[$usage] ?? null))->values(),
            'providers' => Providers::labels(),
            'catalog' => Providers::forScreens(),
            'supervisor_cross' => self::supervisorCross(),
            'cross_modes' => CrossReview::MODES,
            'max_per_pr' => app(ReviewerRules::class)->get()['max_per_pr'],
            'budget' => ['monthly_tokens' => $budget->cap(), 'used' => $budget->usedThisMonth(), 'retention_days' => AiBudget::RETENTION_DAYS, 'usd_per_million' => (float) (app(OrgSettings::class)->get('ai_budget')['usd_per_million'] ?? 0)],
            'usage_month' => AiEvaluation::where('created_at', '>=', now()->startOfMonth())->selectRaw('usage, count(*) as calls, coalesce(sum(input_tokens + output_tokens), 0) as tokens')->groupBy('usage')->get(),
            'precision' => $precision->map(fn ($p) => ['provider' => $p->provider, 'model' => $p->model, 'confirmed' => (int) $p->confirmed, 'decided' => (int) $p->decided, 'percent' => $p->decided ? (int) round(100 * $p->confirmed / $p->decided) : null])->values(),
        ]]);
    }

    public function update(Request $request, string $usage): JsonResponse
    {
        abort_unless(isset(AiProvider::USAGES[$usage]), 404);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['nullable', Rule::in(Providers::keys())],
            'price_in' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'price_out' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'model' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'is_local' => ['sometimes', 'boolean'],
            'api_key' => ['nullable', 'string', 'min:10', 'max:500'],
            'retention_note' => ['nullable', 'string', 'max:255'],
            'accept_policy' => ['sometimes', 'boolean'],
            'daily_limit' => ['sometimes', 'integer', 'min:1', 'max:5000'],
        ], ['model.regex' => 'El modelo solo lleva letras, números, punto, guion, dos puntos y barra.']);
        $row = AiProvider::firstOrNew(['usage' => $usage], ['daily_limit' => 200]);
        $before = $row->exists ? $row->only(['enabled', 'provider', 'model', 'base_url', 'is_local']) : null;
        $local = (bool) ($data['is_local'] ?? false) && ($data['provider'] ?? null) === 'compatible';
        // S38 · Un proveedor «local» puede usar direcciones internas: solo en instalaciones dedicadas (AI_ALLOW_LOCAL=true), nunca en el servidor compartido.
        if ($local && ! config('services.ai.allow_local')) {
            return response()->json(['message' => 'Los proveedores locales solo se permiten en instalaciones dedicadas.', 'errors' => ['is_local' => ['No disponible en este servidor.']]], 422);
        }
        // Si cambia el proveedor o la dirección, hay que volver a pegar la clave (no se manda la guardada a otro destino).
        if ($row->exists && $row->api_key_encrypted && empty($data['api_key']) && (($data['provider'] ?? null) !== $row->provider || (($data['base_url'] ?? null) ?: null) !== ($row->base_url ?: null))) {
            return response()->json(['message' => 'Cambiaste el proveedor o la dirección: vuelve a pegar la clave de API.', 'errors' => ['api_key' => ['Vuelve a pegar la clave.']]], 422);
        }
        $key = ! empty($data['api_key']) ? Crypt::encryptString($data['api_key']) : $row->api_key_encrypted;
        if ($data['enabled'] && (empty($data['provider']) || empty($data['model']) || (! $key && ! $local))) {
            return response()->json(['message' => 'Para activarlo elige el proveedor, el modelo y pega la clave de API (o marca un proveedor local).', 'errors' => ['provider' => ['Completa proveedor, modelo y clave.']]], 422);
        }
        if (($data['provider'] ?? null) === 'compatible' && $data['enabled'] && empty($data['base_url'])) {
            return response()->json(['message' => 'Un proveedor compatible necesita su dirección.', 'errors' => ['base_url' => ['Escribe la dirección.']]], 422);
        }
        if (! $local && ! empty($data['base_url']) && ! str_starts_with($data['base_url'], 'https://')) {
            return response()->json(['message' => 'La dirección debe empezar con https:// (solo un proveedor local puede usar otra).', 'errors' => ['base_url' => ['Debe ser https://']]], 422);
        }
        if ($usage !== 'asistente' && $data['enabled'] && ! $row->policy_accepted_at && empty($data['accept_policy'])) {
            return response()->json(['message' => 'El supervisor y las propuestas envían código y criterios al proveedor: acepta la política de datos para activarlos.', 'errors' => ['accept_policy' => ['Acepta la política de datos.']]], 422);
        }
        $row->fill([
            'enabled' => (bool) $data['enabled'], 'provider' => $data['provider'] ?? null, 'model' => $data['model'] ?? null,
            'base_url' => ($data['provider'] ?? null) === 'compatible' ? ($data['base_url'] ?? null) : null, 'is_local' => $local,
            'api_key_encrypted' => $key, 'retention_note' => $data['retention_note'] ?? $row->retention_note,
            'daily_limit' => (int) ($data['daily_limit'] ?? $row->daily_limit ?? 200),
        ] + self::prices($data));
        if (! empty($data['accept_policy'])) {
            $row->forceFill(['policy_accepted_at' => now(), 'policy_accepted_by' => $request->user()->id]);
            $this->audit->record('settings.ai_policy', 'Aceptó la política de datos del proveedor de IA para «'.AiProvider::USAGES[$usage].'»', null, null, ['provider' => $row->provider, 'model' => $row->model, 'retention' => $row->retention_note]);
        }
        $row->org_id = $this->context->orgId();
        $row->save();
        if ($usage === 'asistente') {
            app(OrgSettings::class)->put('modules', ['ai' => (bool) $data['enabled']], 'Módulo de asistente con IA');
        }
        $this->audit->record('settings.ai', ($data['enabled'] ? 'Activó o cambió' : 'Apagó').' la IA para «'.AiProvider::USAGES[$usage].'»', null, $before, $row->only(['enabled', 'provider', 'model', 'base_url', 'is_local']));

        return response()->json(['message' => $data['enabled'] ? 'Guardado. La clave quedó cifrada y no se vuelve a mostrar.' : 'Apagado.']);
    }

    public function budget(Request $request): JsonResponse
    {
        $data = $request->validate(['monthly_tokens' => ['required', 'integer', 'min:0', 'max:1000000000'], 'usd_per_million' => ['nullable', 'numeric', 'min:0', 'max:10000']]);
        // S37 (D-37-8): el precio por millón de tokens es opcional; solo sirve para mostrar dólares en las estimaciones.
        app(OrgSettings::class)->put('ai_budget', ['monthly_tokens' => (int) $data['monthly_tokens'], 'usd_per_million' => round((float) ($data['usd_per_million'] ?? 0), 2)], 'Cambió el tope mensual de tokens de IA');

        return response()->json(['message' => $data['monthly_tokens'] > 0 ? 'Tope mensual guardado: al 80 % se avisa y al 100 % se detiene.' : 'Sin tope mensual de tokens.']);
    }

    /**
     * S42-3 · Otras IA del supervisor de pull requests: cuáles (hasta lo que fijó el Administrador, D-OIA-3) y el modo.
     */
    public function supervisorCrossUpdate(Request $request, OrgSettings $settings, ReviewerRules $rules): JsonResponse
    {
        $max = $rules->get()['max_per_pr'];
        $data = $request->validate([
            'reviewers' => ['present', 'array', 'max:'.$max], 'reviewers.*' => ['integer', 'min:1'],
            'mode' => ['required', Rule::in(array_keys(CrossReview::MODES))],
        ], ['reviewers.max' => 'En el supervisor de pull requests se usan hasta '.$max.' otras IA (lo fija el Administrador en Otras IA).']);
        $ids = array_values(array_unique(array_map('intval', $data['reviewers'])));
        $found = AiReviewer::whereIn('id', $ids ?: [0])->get();
        if ($found->count() !== count($ids) || $found->contains(fn (AiReviewer $r) => ! $r->ready())) {
            return response()->json(['message' => 'Alguna de las IA elegidas no existe o no está lista (encendida, con clave y política aceptada).', 'errors' => ['reviewers' => ['Revisa las IA elegidas.']]], 422);
        }
        $settings->put('ai_supervisor_cross', ['reviewers' => $ids, 'mode' => $data['mode']], 'Cambió las otras IA del supervisor de pull requests');

        return response()->json(['message' => $ids === [] ? 'El supervisor de pull requests usa solo la IA principal.' : 'Guardado: '.count($ids).' otra(s) IA revisan cada pull request en segundo plano.']);
    }

    /** @return array{reviewers: list<int>, mode: string} */
    public static function supervisorCross(): array
    {
        $cfg = (array) (app(OrgSettings::class)->get('ai_supervisor_cross') ?? []);

        return ['reviewers' => array_values(array_map('intval', (array) ($cfg['reviewers'] ?? []))), 'mode' => CrossReview::mode($cfg['mode'] ?? null)];
    }

    /**
     * S42-5 · Probar conexión antes o después de guardar: lista los modelos de la cuenta y, si hay modelo, hace una consulta
     * mínima. Con la clave guardada solo si no cambió el proveedor ni la dirección (no se manda la clave a otro destino).
     */
    public function test(Request $request, AiClient $client): JsonResponse
    {
        $data = $request->validate([
            'target' => ['required', Rule::in(['uso', 'otra', 'nueva'])],
            'usage' => ['required_if:target,uso', 'nullable', Rule::in(array_keys(AiProvider::USAGES))],
            'id' => ['required_if:target,otra', 'nullable', 'integer', 'min:1'],
            'provider' => ['required', Rule::in(Providers::keys())],
            'model' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'is_local' => ['sometimes', 'boolean'],
            'api_key' => ['nullable', 'string', 'min:10', 'max:500'],
        ]);
        $stored = match ($data['target']) {
            'uso' => AiProvider::where('usage', $data['usage'])->first(),
            'otra' => AiReviewer::findOrFail((int) $data['id']),
            default => null,
        };
        $compatible = $data['provider'] === 'compatible';
        $local = $compatible && (bool) ($data['is_local'] ?? false);
        $baseUrl = $compatible ? ($data['base_url'] ?? null) : null;
        if ($local && ! config('services.ai.allow_local')) {
            return response()->json(['message' => 'Los proveedores locales solo se permiten en instalaciones dedicadas.'], 422);
        }
        if ($compatible && ! $baseUrl) {
            return response()->json(['message' => 'Escribe la dirección del proveedor compatible.'], 422);
        }
        $key = ! empty($data['api_key']) ? Crypt::encryptString($data['api_key']) : null;
        if (! $key && $stored?->api_key_encrypted && $stored->provider === $data['provider'] && ($stored->base_url ?: null) === $baseUrl) {
            $key = $stored->api_key_encrypted;
        }
        if (! $key && ! $local) {
            return response()->json(['message' => 'Pega la clave de API para probar la conexión.'], 422);
        }
        $provider = new AiProvider;
        $provider->forceFill(['provider' => $data['provider'], 'model' => $data['model'] ?? null, 'base_url' => $baseUrl, 'is_local' => $local, 'api_key_encrypted' => $key]);

        $models = [];
        $notes = [];
        try {
            $models = $client->models($provider);
        } catch (RuntimeException $e) {
            if (empty($data['model'])) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            $notes[] = 'No se pudo leer la lista de modelos de la cuenta.';
        }
        $ping = null;
        if (! empty($data['model'])) {
            try {
                $ping = $client->ping($provider);
            } catch (RuntimeException $e) {
                return response()->json(['message' => 'La clave funciona, pero el modelo «'.$data['model'].'» falló: '.$e->getMessage(), 'models' => $models], 422);
            }
        }
        $this->audit->record('settings.ai_test', 'Probó la conexión con '.(Providers::LIST[$data['provider']]['label'] ?? $data['provider']).($ping ? ' · '.$data['model'] : ''), null, null, ['provider' => $data['provider'], 'model' => $data['model'] ?? null, 'ok' => true]);

        return response()->json([
            'message' => trim(($ping ? "Conexión correcta: el modelo respondió en {$ping['ms']} ms." : 'La clave funciona.').' '.($models ? count($models).' modelos disponibles en la cuenta.' : '').' '.implode(' ', $notes)),
            'models' => $models, 'ms' => $ping['ms'] ?? null,
        ]);
    }

    /**
     * Precio por millón de tokens: el que escribió la organización o, si no, el del catálogo para ese modelo.
     *
     * @param  array<string, mixed>  $data
     * @return array{price_in: float|null, price_out: float|null}
     */
    public static function prices(array $data): array
    {
        $price = Providers::price((string) ($data['provider'] ?? ''), $data['model'] ?? null, $data['price_in'] ?? null, $data['price_out'] ?? null);

        return ['price_in' => $price[0] ?? null, 'price_out' => $price[1] ?? null];
    }

    /** @return array<string, mixed> */
    private function row(?AiProvider $p): array
    {
        return [
            'enabled' => (bool) $p?->enabled, 'provider' => $p?->provider, 'model' => $p?->model, 'base_url' => $p?->base_url, 'is_local' => (bool) $p?->is_local,
            'has_key' => (bool) $p?->api_key_encrypted, 'retention_note' => $p?->retention_note, 'daily_limit' => (int) ($p?->daily_limit ?? 200),
            'policy_accepted_at' => $p?->policy_accepted_at?->toIso8601String(), 'ready' => (bool) $p?->ready(),
            'price_in' => $p?->price_in !== null ? (float) $p->price_in : null, 'price_out' => $p?->price_out !== null ? (float) $p->price_out : null,
        ];
    }
}
