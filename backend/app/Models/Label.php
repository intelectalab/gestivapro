<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Etiqueta de color de un proyecto. */
class Label extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'name', 'color'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
