<?php

namespace App\Jobs;

use App\Models\Webhook;
use App\Support\Integrations\Webhooks;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envía un aviso de webhook dentro de la organización dueña del proyecto. Si el destino falla, se vuelve
 * a poner en cola con espera (S25 · SEC-18) hasta completar Webhooks::ATTEMPTS envíos.
 */
class SendWebhook implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, mixed>  $data */
    public function __construct(public string $orgId, public int $webhookId, public string $event, public string $summary, public array $data, public string $at, public int $attempt = 1) {}

    public function handle(OrgContext $context, Webhooks $webhooks): void
    {
        $context->runForOrg($this->orgId, function () use ($webhooks): void {
            $hook = Webhook::find($this->webhookId);
            if (! $hook || ! $hook->active) {
                return;
            }
            $result = $webhooks->send($hook, $this->event, $this->summary, $this->data, $this->at);
            $next = $this->attempt + 1;
            if (! $result['ok'] && $next <= Webhooks::ATTEMPTS) {
                self::dispatch($this->orgId, $this->webhookId, $this->event, $this->summary, $this->data, $this->at, $next)
                    ->delay(now()->addMinutes(Webhooks::RETRY_MINUTES[$next]));
            }
        });
    }
}
