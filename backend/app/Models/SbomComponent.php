<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Componente del inventario vigente de un activo (desde su último SBOM de la rama principal). */
class SbomComponent extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'asset_id', 'name', 'version', 'purl', 'ecosystem', 'license', 'license_status', 'job_id', 'first_seen_at'];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime'];
    }
}
