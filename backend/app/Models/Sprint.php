<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Sprint de un proyecto Scrum. Solo uno puede estar activo. */
class Sprint extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'name', 'goal', 'starts_on', 'ends_on', 'status', 'closed_at'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'closed_at' => 'datetime'];
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
