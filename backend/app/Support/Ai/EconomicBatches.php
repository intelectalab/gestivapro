<?php

namespace App\Support\Ai;

use App\Models\AiProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * D-GRA-3 · Modo económico: la consulta va por los lotes de Anthropic (Message Batches), que cuestan la mitad y pueden
 * tardar hasta 24 horas. Anthropic guarda el pedido hasta 29 días, así que el lote se borra apenas se recoge la respuesta.
 * La dirección es fija: nunca se usa la que trae la respuesta.
 */
class EconomicBatches
{
    public const DISCOUNT = 0.5;

    public static function supports(AiProvider $provider): bool
    {
        return $provider->provider === 'anthropic';
    }

    /** Manda una consulta como lote y devuelve su identificador. */
    public function submit(AiProvider $provider, string $system, string $user, int $maxTokens, string $customId): string
    {
        $waits = app()->runningInConsole() ? array_values((array) config('services.ai.retry_waits', [60, 120])) : [];
        for ($attempt = 0; ; $attempt++) {
            $r = $this->http($provider)->post($this->url(), ['requests' => [['custom_id' => $customId, 'params' => [
                'model' => (string) $provider->model, 'max_tokens' => $maxTokens, 'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ]]]]);
            if ($r->status() === 429 && isset($waits[$attempt])) {
                sleep((int) $waits[$attempt]);

                continue;
            }
            $this->failOn($r);
            $id = (string) $r->json('id');
            if (! $this->validId($id)) {
                throw new RuntimeException('El proveedor de IA no devolvió el lote.');
            }

            return $id;
        }
    }

    /**
     * La respuesta del lote, o null si todavía no está lista. «error» dice por qué no hubo respuesta.
     *
     * @return array{text: string, input_tokens: int, output_tokens: int, ms: int, truncated: bool, error: string|null}|null
     */
    public function collect(AiProvider $provider, string $batchId, string $customId): ?array
    {
        $r = $this->http($provider)->get($this->url($batchId));
        $this->failOn($r);
        if ($r->json('processing_status') !== 'ended') {
            return null;
        }
        $results = $this->http($provider)->get($this->url($batchId).'/results');
        $this->failOn($results);
        foreach (explode("\n", $results->body()) as $line) {
            $row = json_decode(trim($line), true);
            if (! is_array($row) || ($row['custom_id'] ?? null) !== $customId) {
                continue;
            }
            $type = $row['result']['type'] ?? null;
            $message = (array) ($row['result']['message'] ?? []);
            $error = match (true) {
                $type === 'expired' => 'el proveedor no la revisó en 24 horas (no se cobra).',
                $type === 'canceled' => 'se canceló antes de revisarse (no se cobra).',
                $type !== 'succeeded' => 'el proveedor de IA no pudo procesarla (no se cobra).',
                ($message['stop_reason'] ?? null) === 'refusal' => 'el proveedor de IA no quiso responder.',
                default => null,
            };

            return [
                'text' => trim(collect((array) ($message['content'] ?? []))->where('type', 'text')->pluck('text')->implode("\n")),
                'input_tokens' => (int) ($message['usage']['input_tokens'] ?? 0), 'output_tokens' => (int) ($message['usage']['output_tokens'] ?? 0),
                'ms' => 0, 'truncated' => ($message['stop_reason'] ?? null) === 'max_tokens', 'error' => $error,
            ];
        }
        throw new RuntimeException('el lote terminó sin la respuesta de esta parte.');
    }

    public function cancel(AiProvider $provider, string $batchId): void
    {
        $this->http($provider)->post($this->url($batchId).'/cancel');
    }

    /** Borra el lote (pedido y respuesta) del proveedor. */
    public function delete(AiProvider $provider, string $batchId): bool
    {
        $r = $this->http($provider)->delete($this->url($batchId));

        return $r->successful() || $r->status() === 404;
    }

    private function http(AiProvider $provider): PendingRequest
    {
        $key = $provider->api_key_encrypted ? Crypt::decryptString($provider->api_key_encrypted) : '';

        return Http::timeout(60)->withOptions(['allow_redirects' => false])->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01']);
    }

    private function url(?string $batchId = null): string
    {
        if ($batchId !== null && ! $this->validId($batchId)) {
            throw new RuntimeException('Identificador de lote no válido.');
        }

        return rtrim((string) config('services.ai.anthropic_url', 'https://api.anthropic.com'), '/').'/v1/messages/batches'.($batchId !== null ? "/{$batchId}" : '');
    }

    private function validId(string $id): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{5,100}$/', $id);
    }

    private function failOn(Response $r): void
    {
        $status = $r->status();
        match (true) {
            $status === 401, $status === 403 => throw new RuntimeException('El proveedor rechazó la clave de API. Revísala en Configuración › IA.'),
            $status === 429 => throw new AiRateLimited('El proveedor de IA está saturado o llegaste a tu límite con él. Intenta más tarde.'),
            $status >= 300 => throw new RuntimeException("El proveedor de IA respondió {$status}."),
            default => null,
        };
    }
}
