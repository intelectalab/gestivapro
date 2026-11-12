<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S31 (PEN-02, RN-191): política de las pruebas activas de un sitio o API: rutas, ventanas, ritmo y contacto. */
class DastPolicy extends Model
{
    use BelongsToOrg;

    protected $fillable = ['asset_id', 'include_paths', 'exclude_paths', 'windows', 'max_rps', 'max_minutes', 'contact_name', 'contact_email', 'contact_phone', 'updated_by'];

    protected function casts(): array
    {
        return ['include_paths' => 'array', 'exclude_paths' => 'array', 'windows' => 'array'];
    }
}
