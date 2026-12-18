<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** D-GRA · Una parte de una revisión del código: qué archivos trae (sin su contenido) y cómo terminó. */
class AiVerificationPart extends Model
{
    use BelongsToOrg;

    protected $fillable = ['verification_id', 'number', 'status', 'files', 'batch_id', 'batch_deleted', 'submitted_at'];

    protected function casts(): array
    {
        return ['files' => 'array', 'batch_deleted' => 'boolean', 'submitted_at' => 'datetime'];
    }

    public function verification(): BelongsTo
    {
        return $this->belongsTo(AiVerification::class, 'verification_id');
    }
}
