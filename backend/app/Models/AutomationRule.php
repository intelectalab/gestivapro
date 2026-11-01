<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Regla de automatización del proyecto: cuando pasa algo (disparador y condiciones), hace algo (acciones). */
class AutomationRule extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'name', 'trigger', 'conditions', 'actions', 'active', 'runs', 'last_run_at', 'last_error', 'created_by'];

    protected function casts(): array
    {
        return ['conditions' => 'array', 'actions' => 'array', 'active' => 'boolean', 'last_run_at' => 'datetime'];
    }
}
