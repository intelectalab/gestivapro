<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pull request leído de GitHub, con su tamaño y el estado de su revisión. */
class RepoPullRequest extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['repository_id', 'number', 'title', 'author_login', 'author_name', 'state', 'head_branch', 'head_sha', 'additions', 'deletions', 'review_state', 'reviews', 'url', 'opened_at', 'merged_at', 'closed_at', 'remote_updated_at'];

    protected function casts(): array
    {
        return ['reviews' => 'array', 'opened_at' => 'datetime', 'merged_at' => 'datetime', 'closed_at' => 'datetime', 'remote_updated_at' => 'datetime'];
    }

    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    public function size(): int
    {
        return $this->additions + $this->deletions;
    }
}
