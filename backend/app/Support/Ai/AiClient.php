<?php

namespace App\Support\Ai;

use App\Models\AiProvider;
use App\Support\Network\PublicAddress;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * S30 (SUP-01): llamada a la IA de un proveedor (Anthropic, OpenAI, Google u otro compatible con la API de OpenAI).
 * S42-1: los proveedores del catálogo (DeepSeek, Mistral, xAI, Groq, OpenRouter, Qwen, Kimi) usan la API de OpenAI con su
 * dirección fija; además se puede listar los modelos de la cuenta y probar la conexión.
 * Devuelve el texto y los tokens que informa el proveedor. Un proveedor «local» (modelo en la red del cliente, en
 * instalaciones dedicadas o sin internet) puede usar una dirección interna; los demás, solo https pública (S30-5).
 */
class AiClient
{
    /**
     * S51 (OPI-02): si el proveedor responde 429, en la cola (trabajos de consola) se espera y se reintenta sin perder el
     * trabajo: 1 minuto y luego 2 (services.ai.retry_waits, en segundos). Un trabajo de IA dura como máximo 6 minutos.
     * En una pantalla (pedido web) no se espera: se avisa al momento.
     *
     * @return array{text: string, input_tokens: int, output_tokens: int, ms: int}
     */
    public function complete(AiProvider $provider, string $system, string $user, int $maxTokens = 4000, int $timeout = 180): array
    {
        $waits = app()->runningInConsole() ? array_values((array) config('services.ai.retry_waits', [60, 120])) : [];
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->completeOnce($provider, $system, $user, $maxTokens, $timeout);
            } catch (AiRateLimited $e) {
                if (! isset($waits[$attempt])) {
                    throw $e;
                }
                sleep((int) $waits[$attempt]);
            }
        }
    }

    /**
     * «truncated»: la respuesta se cortó en el tope de salida (S51: en Claude Opus 5.5 lo que razona también cuenta ahí).
     *
     * @return array{text: string, input_tokens: int, output_tokens: int, ms: int, truncated: bool}
     */
    private function completeOnce(AiProvider $provider, string $system, string $user, int $maxTokens, int $timeout): array
    {
        $key = $provider->api_key_encrypted ? Crypt::decryptString($provider->api_key_encrypted) : '';
        $started = hrtime(true);
        try {
            [$text, $in, $out, $truncated] = match ($provider->provider) {
                'anthropic' => $this->anthropic($key, (string) $provider->model, $system, $user, $maxTokens, $timeout),
                'google' => $this->google($key, (string) $provider->model, $system, $user, $timeout),
                default => $this->openAiCompatible($key, (string) $provider->model, $system, $user, Providers::baseUrl((string) $provider->provider, $provider->base_url), $provider->provider === 'compatible' && $provider->is_local, $timeout),
            };
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            throw new RuntimeException('El proveedor de IA no respondió. Intenta de nuevo en un momento.');
        }

        return ['text' => trim($text), 'input_tokens' => $in, 'output_tokens' => $out, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'truncated' => $truncated];
    }

    /**
     * S42-5 · Modelos de la cuenta (para elegir al configurar). Devuelve hasta 200 identificadores; vacío si el proveedor
     * no los informa.
     *
     * @return list<string>
     */
    public function models(AiProvider $provider): array
    {
        $key = $provider->api_key_encrypted ? Crypt::decryptString($provider->api_key_encrypted) : '';
        $kind = (string) $provider->provider;
        try {
            if ($kind === 'anthropic') {
                $r = Http::timeout(20)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
                    ->get(rtrim((string) config('services.ai.anthropic_url', 'https://api.anthropic.com'), '/').'/v1/models', ['limit' => 100]);
                $this->failOn($r);
                $ids = collect($r->json('data') ?? [])->pluck('id');
            } elseif ($kind === 'google') {
                $r = Http::timeout(20)->withHeaders(['x-goog-api-key' => $key])->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 200]);
                $this->failOn($r);
                $ids = collect($r->json('models') ?? [])->filter(fn ($m) => in_array('generateContent', (array) ($m['supportedGenerationMethods'] ?? []), true))
                    ->map(fn ($m) => preg_replace('#^models/#', '', (string) ($m['name'] ?? '')));
            } else {
                $base = Providers::baseUrl($kind, $provider->base_url);
                $this->assertAddress($base, $kind === 'compatible' && $provider->is_local);
                $http = Http::timeout(20)->withOptions(['allow_redirects' => false]);
                if ($key !== '') {
                    $http = $http->withToken($key);
                }
                $r = $http->get(rtrim($base, '/').'/v1/models');
                $this->failOn($r);
                $ids = collect($r->json('data') ?? [])->pluck('id');
            }
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            throw new RuntimeException('El proveedor de IA no respondió. Revisa la dirección e intenta de nuevo.');
        }

        return $ids->filter(fn ($id) => is_string($id) && preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $id))->unique()->sort()->take(200)->values()->all();
    }

    /**
     * S42-5 · Probar conexión: una consulta mínima con el modelo elegido. Devuelve cuánto tardó y los tokens.
     *
     * @return array{ms: int, input_tokens: int, output_tokens: int}
     */
    public function ping(AiProvider $provider): array
    {
        $r = $this->complete($provider, 'Responde solo con la palabra OK.', 'Prueba de conexión desde GestivaPro.', 16);

        return ['ms' => $r['ms'], 'input_tokens' => $r['input_tokens'], 'output_tokens' => $r['output_tokens']];
    }

    private function assertAddress(string $base, bool $local): void
    {
        $host = (string) parse_url($base, PHP_URL_HOST);
        if (! $local && (! str_starts_with($base, 'https://') || $host === '' || ! PublicAddress::isPublicHost($host))) {
            throw new RuntimeException('La dirección del proveedor debe ser https:// y pública (o marcarse como proveedor local).');
        }
    }

    /** @return array{0: string, 1: int, 2: int, 3: bool} */
    private function anthropic(string $key, string $model, string $system, string $user, int $maxTokens, int $timeout): array
    {
        $r = Http::timeout($timeout)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'anthropic-beta' => 'server-side-fallback-2026-07-01'])
            ->post(rtrim((string) config('services.ai.anthropic_url', 'https://api.anthropic.com'), '/').'/v1/messages', [
                'model' => $model, 'max_tokens' => $maxTokens, 'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]], 'fallbacks' => 'default',
            ]);
        $this->failOn($r);
        if ($r->json('stop_reason') === 'refusal') {
            throw new RuntimeException('El proveedor de IA no quiso responder.');
        }

        return [collect($r->json('content') ?? [])->where('type', 'text')->pluck('text')->implode("\n"), (int) $r->json('usage.input_tokens', 0), (int) $r->json('usage.output_tokens', 0), $r->json('stop_reason') === 'max_tokens'];
    }

    /** @return array{0: string, 1: int, 2: int, 3: bool} */
    private function openAiCompatible(string $key, string $model, string $system, string $user, string $base, bool $local, int $timeout): array
    {
        $this->assertAddress($base, $local);
        $http = Http::timeout($timeout)->withOptions(['allow_redirects' => false]);
        if ($key !== '') {
            $http = $http->withToken($key);
        }
        $r = $http->post(rtrim($base, '/').'/v1/chat/completions', ['model' => $model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]]);
        $this->failOn($r);

        return [(string) $r->json('choices.0.message.content'), (int) $r->json('usage.prompt_tokens', 0), (int) $r->json('usage.completion_tokens', 0), $r->json('choices.0.finish_reason') === 'length'];
    }

    /** @return array{0: string, 1: int, 2: int, 3: bool} */
    private function google(string $key, string $model, string $system, string $user, int $timeout): array
    {
        $r = Http::timeout($timeout)->withHeaders(['x-goog-api-key' => $key])
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', [
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            ]);
        $this->failOn($r);

        return [collect($r->json('candidates.0.content.parts') ?? [])->pluck('text')->implode("\n"), (int) $r->json('usageMetadata.promptTokenCount', 0), (int) $r->json('usageMetadata.candidatesTokenCount', 0), $r->json('candidates.0.finishReason') === 'MAX_TOKENS'];
    }

    private function failOn(Response $r): void
    {
        $status = $r->status();
        match (true) {
            $status === 401, $status === 403 => throw new RuntimeException('El proveedor rechazó la clave de API. Revísala en Configuración › IA.'),
            $status === 429 => throw new AiRateLimited('El proveedor de IA está saturado o llegaste a tu límite con él. Intenta más tarde.'),
            $status >= 400 => throw new RuntimeException("El proveedor de IA respondió {$status}."),
            default => null,
        };
    }
}
