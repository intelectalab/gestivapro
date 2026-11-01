<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Fase del ciclo de vida de un proyecto. Solo una está «en curso». */
class LifecyclePhase extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'name', 'position', 'status', 'started_at', 'approved_by', 'approved_at', 'forced'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'approved_at' => 'datetime', 'forced' => 'boolean'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function gates(): HasMany
    {
        return $this->hasMany(LifecycleGate::class, 'phase_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
