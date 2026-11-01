<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Archivo original recibido de un motor, guardado fuera de la carpeta pública con su huella. */
class ScanArtifact extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['job_id', 'engine', 'format', 'original_name', 'path', 'sha256', 'bytes', 'results', 'created_at'];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ScanJob::class, 'job_id');
    }
}
