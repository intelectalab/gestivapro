<?php

namespace App\Jobs;

use App\Models\Webhook;
use App\Support\Integrations\Webhooks;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Envía un aviso de webhook dentro de la organización dueña del proyecto. */
class SendWebhook implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, mixed>  $data */
    public function __construct(public string $orgId, public int $webhookId, public string $event, public string $summary, public array $data, public string $at) {}

    public function handle(OrgContext $context, Webhooks $webhooks): void
    {
        $context->runForOrg($this->orgId, function () use ($webhooks): void {
            $hook = Webhook::find($this->webhookId);
            if ($hook && $hook->active) {
                $webhooks->send($hook, $this->event, $this->summary, $this->data, $this->at);
            }
        });
    }
}
