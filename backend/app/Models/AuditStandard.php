<?php

namespace App\Models;

use App\Support\Tenancy\SharedCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Norma del catálogo de auditorías (S11-1): de fábrica (org_id nulo) o propia de la organización. */
class AuditStandard extends Model
{
    use SharedCatalog;

    public const DIMENSIONS = ['seguridad' => 'Seguridad', 'calidad' => 'Calidad', 'dependencias' => 'Dependencias', 'procesos' => 'Procesos', 'cumplimiento' => 'Cumplimiento'];

    protected $fillable = ['code', 'name', 'version', 'source_url', 'attribution', 'dimension', 'has_levels'];

    protected function casts(): array
    {
        return ['has_levels' => 'boolean'];
    }

    public function controls(): HasMany
    {
        return $this->hasMany(AuditControl::class, 'standard_id')->orderBy('sort');
    }
}
