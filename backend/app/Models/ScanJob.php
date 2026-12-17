<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Trabajo de escaneo: lo que envió el CI, lo que se subió a mano o lo que corre un runner. */
class ScanJob extends Model
{
    use BelongsToOrg;

    public const SOURCES = ['ci', 'subido', 'manual', 'diario', 'semanal', 'servidor']; // D-SRV-2: «servidor» = subido desde dentro del servidor

    protected $fillable = ['project_id', 'asset_id', 'source', 'status', 'engines', 'zap_mode', 'timeout_min', 'runner_id', 'requested_by', 'ci_token_id', 'commit_sha', 'branch', 'scope', 'pr_number', 'source_branch', 'branch_diff', 'stop_requested_at', 'stop_requested_by', 'with_session', 'attempts', 'summary', 'log', 'error', 'queued_at', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['engines' => 'array', 'summary' => 'array', 'branch_diff' => 'array', 'pr_number' => 'integer', 'with_session' => 'boolean', 'stop_requested_at' => 'datetime', 'queued_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** S25 (SEC-17): un escaneo de rama o de pull request no toca los hallazgos de la rama principal. */
    public function isBranchScan(): bool
    {
        return $this->scope === 'rama';
    }

    /**
     * ¿El escaneo es de la rama principal del activo? Lo es si no trae pull request y su rama es la del
     * activo (o no trae rama). Si el activo no tiene rama anotada, cuentan «main» y «master».
     */
    public static function scopeFor(SecAsset $asset, ?string $branch, ?int $pr): string
    {
        if ($pr !== null) {
            return 'rama';
        }
        if ($branch === null || $branch === '') {
            return 'principal';
        }
        $main = $asset->branch ? [$asset->branch] : ['main', 'master'];

        return in_array($branch, $main, true) ? 'principal' : 'rama';
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SecAsset::class, 'asset_id');
    }

    public function runner(): BelongsTo
    {
        return $this->belongsTo(ScanRunner::class, 'runner_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(ScanArtifact::class, 'job_id');
    }

    /** Agrega una línea a la bitácora del trabajo (con hora). */
    public function appendLog(string $line): void
    {
        $this->log = mb_substr(trim(($this->log ?? '')."\n".now()->format('H:i:s').' '.$line), -20000);
    }
}
