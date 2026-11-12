<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\Eloquent\Model;

/** Escribe en la bitácora con la organización, la persona y el equipo del pedido actual. */
class AuditLogger
{
    public function __construct(private readonly OrgContext $context, private readonly AuditChain $chain) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $action, string $summary, ?Model $subject = null, ?array $before = null, ?array $after = null): AuditLog
    {
        $request = request();

        return $this->chain->append([
            'org_id' => $this->context->orgId(),
            'user_id' => auth()->id(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey() !== null ? (string) $subject->getKey() : null,
            'summary' => $summary,
            'before' => $before,
            'after' => $after,
            'ip' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 255) : null,
        ]);
    }
}
