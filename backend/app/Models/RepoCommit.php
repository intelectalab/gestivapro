<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Commit leído de GitHub (solo datos: mensaje, autor y fecha). */
class RepoCommit extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['repository_id', 'sha', 'message', 'author_name', 'author_login', 'committed_at', 'url'];

    protected function casts(): array
    {
        return ['committed_at' => 'datetime'];
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
