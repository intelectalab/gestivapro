<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un commit o un PR que menciona la clave de una incidencia. */
class IssueCodeLink extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['issue_id', 'commit_id', 'pull_request_id'];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function commit(): BelongsTo
    {
        return $this->belongsTo(RepoCommit::class, 'commit_id');
    }

    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(RepoPullRequest::class, 'pull_request_id');
    }
}
