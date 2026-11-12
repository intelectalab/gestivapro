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
 * Devuelve el texto y los tokens que informa el proveedor. Un proveedor «local» (modelo en la red del cliente, en
 * instalaciones dedicadas o sin internet) puede usar una dirección interna; los demás, solo https pública (S30-5).
 */
class AiClient
{
    /** @return array{text: string, input_tokens: int, output_tokens: int, ms: int} */
    public function complete(AiProvider $provider, string $system, string $user, int $maxTokens = 4000): array
    {
        $key = $provider->api_key_encrypted ? Crypt::decryptString($provider->api_key_encrypted) : '';
        $started = hrtime(true);
        try {
            [$text, $in, $out] = match ($provider->provider) {
                'anthropic' => $this->anthropic($key, (string) $provider->model, $system, $user, $maxTokens),
                'google' => $this->google($key, (string) $provider->model, $system, $user),
                default => $this->openAiCompatible($key, (string) $provider->model, $system, $user, $provider->provider === 'compatible' ? (string) $provider->base_url : 'https://api.openai.com', $provider->is_local),
            };
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            throw new RuntimeException('El proveedor de IA no respondió. Intenta de nuevo en un momento.');
        }

        return ['text' => trim($text), 'input_tokens' => $in, 'output_tokens' => $out, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)];
    }

    /** @return array{0: string, 1: int, 2: int} */
    private function anthropic(string $key, string $model, string $system, string $user, int $maxTokens): array
    {
        $r = Http::timeout(180)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'anthropic-beta' => 'server-side-fallback-2026-07-01'])
            ->post(rtrim((string) config('services.ai.anthropic_url', 'https://api.anthropic.com'), '/').'/v1/messages', [
                'model' => $model, 'max_tokens' => $maxTokens, 'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]], 'fallbacks' => 'default',
            ]);
        $this->failOn($r);
        if ($r->json('stop_reason') === 'refusal') {
            throw new RuntimeException('El proveedor de IA no quiso responder.');
        }

        return [collect($r->json('content') ?? [])->where('type', 'text')->pluck('text')->implode("\n"), (int) $r->json('usage.input_tokens', 0), (int) $r->json('usage.output_tokens', 0)];
    }

    /** @return array{0: string, 1: int, 2: int} */
    private function openAiCompatible(string $key, string $model, string $system, string $user, string $base, bool $local): array
    {
        $host = (string) parse_url($base, PHP_URL_HOST);
        if (! $local && (! str_starts_with($base, 'https://') || $host === '' || ! PublicAddress::isPublicHost($host))) {
            throw new RuntimeException('La dirección del proveedor debe ser https:// y pública (o marcarse como proveedor local).');
        }
        $http = Http::timeout(180)->withOptions(['allow_redirects' => false]);
        if ($key !== '') {
            $http = $http->withToken($key);
        }
        $r = $http->post(rtrim($base, '/').'/v1/chat/completions', ['model' => $model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]]);
        $this->failOn($r);

        return [(string) $r->json('choices.0.message.content'), (int) $r->json('usage.prompt_tokens', 0), (int) $r->json('usage.completion_tokens', 0)];
    }

    /** @return array{0: string, 1: int, 2: int} */
    private function google(string $key, string $model, string $system, string $user): array
    {
        $r = Http::timeout(180)->withHeaders(['x-goog-api-key' => $key])
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', [
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            ]);
        $this->failOn($r);

        return [collect($r->json('candidates.0.content.parts') ?? [])->pluck('text')->implode("\n"), (int) $r->json('usageMetadata.promptTokenCount', 0), (int) $r->json('usageMetadata.candidatesTokenCount', 0)];
    }

    private function failOn(Response $r): void
    {
        $status = $r->status();
        match (true) {
            $status === 401, $status === 403 => throw new RuntimeException('El proveedor rechazó la clave de API. Revísala en Configuración › IA.'),
            $status === 429 => throw new RuntimeException('El proveedor de IA está saturado o llegaste a tu límite con él. Intenta más tarde.'),
            $status >= 400 => throw new RuntimeException("El proveedor de IA respondió {$status}."),
            default => null,
        };
    }
}
