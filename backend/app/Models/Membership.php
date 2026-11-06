<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pertenencia de una persona a una organización, con su rol. */
class Membership extends Model
{
    use BelongsToOrg;

    protected $fillable = ['user_id', 'role_id', 'status', 'invited_by', 'capacity_hours'];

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
}
