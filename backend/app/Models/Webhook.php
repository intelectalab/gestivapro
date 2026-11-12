<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Webhook de salida de un proyecto: avisa de eventos a otro sistema (genérico firmado o Slack). */
class Webhook extends Model
{
    use BelongsToOrg;

    public const EVENTS = ['issue.created', 'issue.moved', 'deployment.created', 'lifecycle.phase', 'release.published', 'gate_exception.expired'];

    protected $fillable = ['project_id', 'name', 'url', 'format', 'secret_encrypted', 'events', 'active', 'last_status', 'last_error', 'last_sent_at', 'created_by'];

    protected $hidden = ['secret_encrypted'];

    protected function casts(): array
    {
        return ['secret_encrypted' => 'encrypted', 'events' => 'array', 'active' => 'boolean', 'last_sent_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
