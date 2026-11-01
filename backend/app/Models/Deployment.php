<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro de qué versión se instaló en un entorno. Lo firmado no se cambia ni se borra (lo impide la base). */
class Deployment extends Model
{
    use BelongsToOrg;

    public const STATUSES = ['correcto', 'fallido', 'revertido'];

    protected $fillable = ['project_id', 'environment_id', 'version_id', 'version_label', 'commit_sha', 'artifact_sha256', 'source', 'external_id', 'status', 'notes', 'mfa_confirmed', 'deployed_by', 'deployed_by_name', 'deployed_at', 'signature', 'status_changed_by', 'status_changed_at'];

    protected function casts(): array
    {
        return ['mfa_confirmed' => 'boolean', 'deployed_at' => 'datetime', 'status_changed_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    public function deployer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deployed_by');
    }
}
