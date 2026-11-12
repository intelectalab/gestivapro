<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S32 (GAN-01): calendario laboral guardado de la organización (project_id nulo) o de un proyecto. */
class WorkCalendarSetting extends Model
{
    use BelongsToOrg;

    protected $table = 'work_calendars';

    protected $fillable = ['project_id', 'country', 'workdays', 'extra_holidays', 'working_days', 'updated_by'];

    protected function casts(): array
    {
        return ['workdays' => 'array', 'extra_holidays' => 'array', 'working_days' => 'array'];
    }
}
