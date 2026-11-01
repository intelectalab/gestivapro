<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Plantilla propia: configuración (y, si se pidió, incidencias) guardada desde un proyecto. */
class ProjectTemplate extends Model
{
    use BelongsToOrg, SoftDeletes;

    protected $fillable = ['name', 'description', 'config', 'issues', 'created_by'];

    protected function casts(): array
    {
        return ['config' => 'array', 'issues' => 'array'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
