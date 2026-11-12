<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S34 (IAS-02, RN-201): conjunto de casos adversariales versionado, sin datos reales. No se edita: cada cambio es una versión nueva. */
class AiDataset extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['name', 'version', 'categories', 'cases', 'sha256', 'created_by'];

    protected function casts(): array
    {
        return ['cases' => 'array', 'version' => 'integer'];
    }
}
