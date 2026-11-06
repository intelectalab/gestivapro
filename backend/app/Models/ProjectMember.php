<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Integrante de un proyecto con su rol de proyecto. */
class ProjectMember extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'user_id', 'role_id', 'added_by', 'capacity_points'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Sin los superadministradores: sus datos no aparecen en listas ni selectores de la organización.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithoutPlatformAdmins(Builder $query): void
    {
        $query->whereHas('user', fn (Builder $u) => $u->where('is_platform_admin', false));
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
