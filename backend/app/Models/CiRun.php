<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ejecución de integración continua (GitHub Actions). */
class CiRun extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['repository_id', 'external_id', 'number', 'name', 'branch', 'head_sha', 'result', 'summary', 'steps', 'duration_seconds', 'url', 'started_at'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'started_at' => 'datetime'];
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
