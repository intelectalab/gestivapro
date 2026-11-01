<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Copia de seguridad de toda la base (de la plataforma, sin organización). */
class Backup extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['file', 'bytes', 'sha256', 'origin', 'weekly', 'note', 'status', 'error', 'created_by', 'restore_tested_at', 'restore_ok', 'restore_detail'];

    protected function casts(): array
    {
        return ['weekly' => 'boolean', 'restore_ok' => 'boolean', 'bytes' => 'integer', 'restore_tested_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
