<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Qué versión de cada texto legal aceptó la organización, quién y cuándo. */
class OrgConsent extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['user_id', 'kind', 'version', 'ip', 'accepted_at'];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime'];
    }
}
