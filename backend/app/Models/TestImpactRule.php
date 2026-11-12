<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S30 (PRU-04): si un PR toca estas rutas, deben correr estas suites. */
class TestImpactRule extends Model
{
    use BelongsToOrg;

    protected $table = 'test_impact_map';

    protected $fillable = ['project_id', 'path_glob', 'module', 'suites'];

    protected function casts(): array
    {
        return ['suites' => 'array'];
    }
}
