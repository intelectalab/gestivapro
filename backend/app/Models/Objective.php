<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Objetivo de la organización para un trimestre, con sus resultados clave y proyectos vinculados. */
class Objective extends Model
{
    use BelongsToOrg;

    protected $fillable = ['title', 'description', 'period', 'owner_id', 'created_by'];

    protected function casts(): array
    {
        return [];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function keyResults(): HasMany
    {
        return $this->hasMany(KeyResult::class)->orderBy('position')->orderBy('id');
    }
}
