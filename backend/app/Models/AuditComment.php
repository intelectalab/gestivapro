<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Comentario entre el cliente auditado y el equipo de la auditoría (S11-6). */
class AuditComment extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['audit_id', 'user_id', 'user_name', 'body', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
