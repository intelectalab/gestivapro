<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S29 (PRU-01): resultado de una prueba. Un fallo se clasifica en producto, entorno o inestable; nunca se oculta. */
class TestResult extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['run_id', 'case_id', 'name', 'status', 'classification', 'classified_by', 'retried_pass', 'message', 'duration_ms', 'evidence_path', 'evidence_sha256'];

    protected $hidden = ['evidence_path'];

    protected function casts(): array
    {
        return ['retried_pass' => 'boolean'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(TestRun::class, 'run_id');
    }
}
