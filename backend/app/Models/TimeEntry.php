<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Horas trabajadas por una persona en un proyecto (y, si se indica, en una incidencia). */
class TimeEntry extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'issue_id', 'user_id', 'worked_on', 'minutes', 'note', 'source'];

    protected function casts(): array
    {
        return ['worked_on' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
