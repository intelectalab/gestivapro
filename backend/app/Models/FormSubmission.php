<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Envío de un formulario: la incidencia que creó y, si fue público, la huella de la IP. */
class FormSubmission extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['form_id', 'issue_id', 'user_id', 'ip_hash', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
