<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** S29 (PRU-01): una ejecución de pruebas: un JUnit del CI o las ejecuciones manuales de QA. */
class TestRun extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'delivery_id', 'commit_sha', 'tested_sha', 'suite', 'environment', 'source', 'totals', 'user_id'];

    protected function casts(): array
    {
        return ['totals' => 'array'];
    }

    public function results(): HasMany
    {
        return $this->hasMany(TestResult::class, 'run_id');
    }
}
