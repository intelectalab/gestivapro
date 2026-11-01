<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Activo de seguridad de un proyecto: repositorio, dirección web (DAST), imagen de contenedor o archivo ZIP. */
class SecAsset extends Model
{
    use BelongsToOrg;

    public const KINDS = ['repo', 'url', 'image', 'zip'];

    public const CRITICALITIES = ['critica', 'alta', 'media', 'baja'];

    public const ENVIRONMENTS = ['desarrollo', 'qa', 'preproduccion', 'produccion'];

    /** Un activo nuevo está activo (igual que en la base), también antes de volver a leerlo. */
    protected $attributes = ['active' => true];

    protected $fillable = ['project_id', 'kind', 'name', 'ref', 'branch', 'criticality', 'environment', 'auth_path', 'auth_sha256', 'auth_expires_on', 'auth_uploaded_by', 'auth_uploaded_at', 'file_path', 'file_sha256', 'file_bytes', 'active', 'created_by'];

    protected $hidden = ['auth_path', 'file_path'];

    protected function casts(): array
    {
        return ['auth_expires_on' => 'date', 'auth_uploaded_at' => 'datetime', 'active' => 'boolean'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(ScanJob::class, 'asset_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class, 'asset_id');
    }

    /** Una dirección web solo se escanea con ZAP si tiene carta de autorización vigente. */
    public function authorizationValid(): bool
    {
        return $this->kind === 'url' && $this->auth_path !== null && $this->auth_expires_on !== null && ! $this->auth_expires_on->isPast();
    }

    public function profile(): HasOne
    {
        return $this->hasOne(ScanProfile::class, 'asset_id');
    }
}
