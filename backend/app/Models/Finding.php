<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hallazgo consolidado: uno por activo y huella, aunque lo vean varios escaneos o motores. */
class Finding extends Model
{
    use BelongsToOrg;

    public const LEVELS = ['critica', 'alta', 'media', 'baja'];

    protected $fillable = ['project_id', 'asset_id', 'fingerprint', 'title', 'category', 'engine', 'rule_id', 'cwe', 'cve', 'package', 'package_version', 'fixed_version', 'cvss', 'severity', 'priority', 'priority_reason', 'status', 'file', 'line', 'location', 'snippet', 'description', 'first_seen_job_id', 'last_seen_job_id', 'first_seen_at', 'last_seen_at', 'closed_at', 'reopened_count'];

    protected function casts(): array
    {
        return ['cvss' => 'float', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SecAsset::class, 'asset_id');
    }
}
