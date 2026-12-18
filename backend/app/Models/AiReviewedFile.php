<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** D-GRA-5 · Última versión de un archivo que revisó la IA (huella de git), para revisar después solo lo que cambió. */
class AiReviewedFile extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['asset_id', 'focus', 'path', 'sha', 'verification_id', 'reviewed_at'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }
}
