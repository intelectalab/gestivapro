<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Repositorio de GitHub conectado a un proyecto. El token y el secreto del webhook se guardan cifrados y nunca se devuelven. */
class Repository extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'provider', 'owner', 'name', 'default_branch', 'token_encrypted', 'token_hint', 'token_can_write', 'hook_token', 'hook_secret_encrypted', 'options', 'large_pr_lines', 'sync_enabled', 'last_synced_at', 'last_sync_error', 'last_hook_at', 'connected_by'];

    protected $hidden = ['token_encrypted', 'hook_secret_encrypted'];

    protected function casts(): array
    {
        return ['token_encrypted' => 'encrypted', 'hook_secret_encrypted' => 'encrypted', 'options' => 'array', 'token_can_write' => 'boolean', 'sync_enabled' => 'boolean', 'last_synced_at' => 'datetime', 'last_hook_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function commits(): HasMany
    {
        return $this->hasMany(RepoCommit::class);
    }

    public function pullRequests(): HasMany
    {
        return $this->hasMany(RepoPullRequest::class);
    }

    public function ciRuns(): HasMany
    {
        return $this->hasMany(CiRun::class);
    }

    public function releases(): HasMany
    {
        return $this->hasMany(RepoRelease::class);
    }

    public function fullName(): string
    {
        return $this->owner.'/'.$this->name;
    }

    public function hasToken(): bool
    {
        return ! empty($this->getRawOriginal('token_encrypted'));
    }

    /** Estado al que se mueve la incidencia en cada automatismo (null = apagado). */
    public function option(string $key): ?int
    {
        $value = ($this->options ?? [])[$key] ?? null;

        return $value ? (int) $value : null;
    }
}
