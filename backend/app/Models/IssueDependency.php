<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dependencia entre incidencias: «blocker» bloquea a «blocked». */
class IssueDependency extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['project_id', 'blocker_id', 'blocked_id', 'created_by', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function blocker(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'blocker_id');
    }

    public function blocked(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'blocked_id');
    }
}
