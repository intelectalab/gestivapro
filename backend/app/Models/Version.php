<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Versión de un proyecto (2.3, 2.4…) con su fecha de entrega. Las incidencias se asignan a una versión. */
class Version extends Model
{
    use BelongsToOrg;

    public const STATUSES = ['planificada', 'en_curso', 'liberada', 'cancelada'];

    protected $fillable = ['project_id', 'name', 'description', 'release_on', 'status', 'released_at', 'released_by'];

    protected function casts(): array
    {
        return ['release_on' => 'date', 'released_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
