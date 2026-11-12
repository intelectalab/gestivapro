<?php

namespace App\Support\Integrations;

use App\Jobs\SendWebhook;
use App\Models\Project;
use App\Models\Webhook;
use App\Support\Network\PublicAddress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Webhooks de salida: avisan de un evento del proyecto a otro sistema.
 *  - genérico: JSON firmado con HMAC-SHA256. X-GestivaPro-Signature firma «marca de tiempo.cuerpo»
 *    (la marca va en X-GestivaPro-Timestamp, en segundos): así un aviso viejo no se puede reenviar.
 *    X-TaskFlow-Signature, el nombre anterior, sigue firmando solo el cuerpo, para no romper a nadie;
 *  - Slack: el texto del aviso, en el formato de los «Incoming Webhooks».
 * Se envían después de responder al navegador, sin seguir redirecciones y solo a direcciones públicas.
 * S25 (SEC-18): si el destino falla, se reintenta en cola hasta 3 veces en total (al minuto y a los 5 minutos).
 */
class Webhooks
{
    /** Envíos en total (el primero y dos reintentos) y minutos de espera antes de cada reintento. */
    public const ATTEMPTS = 3;

    public const RETRY_MINUTES = [2 => 1, 3 => 5];

    public const EVENT_LABELS = [
        'issue.created' => 'Incidencia creada',
        'issue.moved' => 'Incidencia cambió de estado',
        'deployment.created' => 'Despliegue registrado',
        'lifecycle.phase' => 'Cambio de fase del ciclo de vida',
        'release.published' => 'Release publicado en GitHub',
        'gate_exception.expired' => 'Venció una excepción de la compuerta de entrega',
    ];

    /** @param  array<string, mixed>  $data */
    public static function dispatch(Project $project, string $event, string $summary, array $data = []): void
    {
        $ids = Webhook::where('project_id', $project->id)->where('active', true)->whereJsonContains('events', $event)->pluck('id');
        foreach ($ids as $id) {
            SendWebhook::dispatchAfterResponse($project->org_id, $id, $event, $summary, $data + ['project' => $project->key], now()->toIso8601String());
        }
    }

    /**
     * Envía el aviso y guarda el resultado en el webhook.
     *
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, status: int|null, error: string|null}
     */
    public function send(Webhook $hook, string $event, string $summary, array $data, string $at): array
    {
        $result = ['ok' => false, 'status' => null, 'error' => null];

        // Se revisa otra vez al enviar: el nombre pudo cambiar de dirección después de guardarlo.
        if ($problem = PublicAddress::webhookProblem($hook->url)) {
            $result['error'] = $problem;
        } else {
            $body = $hook->format === 'slack'
                ? json_encode(['text' => "[{$data['project']}] {$summary}"], JSON_UNESCAPED_UNICODE)
                : json_encode(['event' => $event, 'summary' => $summary, 'data' => $data, 'sent_at' => $at], JSON_UNESCAPED_UNICODE);

            $timestamp = (string) now()->getTimestamp();
            $signature = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, (string) $hook->secret_encrypted);
            $legacy = 'sha256='.hash_hmac('sha256', (string) $body, (string) $hook->secret_encrypted);

            try {
                $response = Http::withBody((string) $body, 'application/json')
                    ->withHeaders([
                        'User-Agent' => 'GestivaPro-Webhook',
                        'X-GestivaPro-Event' => $event,
                        'X-GestivaPro-Timestamp' => $timestamp,
                        'X-GestivaPro-Signature' => $signature,
                        // Las cabeceras con el nombre anterior siguen llegando, para quien ya las valida.
                        'X-TaskFlow-Event' => $event,
                        'X-TaskFlow-Signature' => $legacy,
                    ])
                    ->withOptions(['allow_redirects' => false])
                    ->timeout(10)->connectTimeout(5)
                    ->post($hook->url);
                $result['status'] = $response->status();
                $result['ok'] = $response->successful();
                $result['error'] = $response->successful() ? null : "El destino respondió {$response->status()}.";
            } catch (ConnectionException) {
                $result['error'] = 'No se pudo conectar con el destino.';
            } catch (Throwable) {
                $result['error'] = 'No se pudo enviar el aviso.';
            }
        }

        $hook->forceFill(['last_status' => $result['status'], 'last_error' => $result['error'], 'last_sent_at' => now()])->save();

        return $result;
    }
}
