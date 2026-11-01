<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Entorno de un proyecto (Desarrollo, Staging, Producción u otro). */
class Environment extends Model
{
    use BelongsToOrg;

    public const KINDS = ['desarrollo', 'staging', 'produccion', 'otro'];

    protected $fillable = ['project_id', 'name', 'kind', 'position'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    public function isProduction(): bool
    {
        return $this->kind === 'produccion';
    }
}
