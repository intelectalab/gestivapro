<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * S28 (ENT-01): expediente de entrega de un pull request (o de un commit de rama sin PR). Todo lo que se
 * revisa y aprueba queda atado a su commit cabeza (head_sha); un commit nuevo vuelve a la revisión automática.
 */
class Delivery extends Model
{
    use BelongsToOrg;

    public const STATES = [
        'abierto' => 'Abierto', 'revision_automatica' => 'Revisión automática', 'correccion' => 'Corrección', 'qa' => 'QA funcional',
        'seguridad' => 'Validación de seguridad', 'aprobacion' => 'Esperando aprobación', 'aprobado' => 'Aprobado', 'fusionado' => 'Fusionado',
        'rechazado' => 'Rechazado', 'bloqueado' => 'Bloqueado', 'liberado' => 'Liberado',
    ];

    /** Estados en los que el expediente ya no avanza solo. */
    public const FINAL = ['fusionado', 'liberado'];

    protected $fillable = ['project_id', 'asset_id', 'delivery_key', 'pr_number', 'title', 'source_branch', 'target_branch', 'head_sha', 'tested_sha', 'author_logins', 'state', 'state_before_block', 'block_reason', 'gate', 'merged_without_approval', 'merged_at', 'evaluated_at', 'changed_files'];

    protected function casts(): array
    {
        return ['changed_files' => 'array', 'author_logins' => 'array', 'merged_without_approval' => 'boolean', 'merged_at' => 'datetime', 'evaluated_at' => 'datetime', 'pr_number' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SecAsset::class, 'asset_id');
    }

    public function commits(): HasMany
    {
        return $this->hasMany(DeliveryCommit::class)->orderByDesc('id');
    }

    public function controls(): HasMany
    {
        return $this->hasMany(DeliveryControl::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(DeliveryTask::class);
    }

    public function label(): string
    {
        return $this->pr_number ? "PR #{$this->pr_number}" : 'Commit '.substr((string) $this->head_sha, 0, 7);
    }
}
