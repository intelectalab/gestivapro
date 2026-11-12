<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S33: una tarea dentro de una línea base (sus fechas de ese momento). */
class GanttBaselineItem extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['baseline_id', 'issue_id', 'title', 'start_on', 'due_on'];

    protected function casts(): array
    {
        return ['start_on' => 'date', 'due_on' => 'date'];
    }
}
