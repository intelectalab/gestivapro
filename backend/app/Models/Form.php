<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Formulario (público o interno) cuyos envíos crean incidencias. */
class Form extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'name', 'intro', 'access', 'type_id', 'token', 'active', 'fields', 'submissions', 'created_by'];

    protected function casts(): array
    {
        return ['fields' => 'array', 'active' => 'boolean'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
