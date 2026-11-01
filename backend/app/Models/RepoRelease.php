<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Release publicado en GitHub y la versión del proyecto a la que corresponde. */
class RepoRelease extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['repository_id', 'external_id', 'tag', 'name', 'published_at', 'url', 'version_id', 'version_manual'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'version_manual' => 'boolean'];
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }
}
