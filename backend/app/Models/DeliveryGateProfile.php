<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S28 (ENT-02): si un control es obligatorio en un nivel de riesgo (la organización puede cambiar los de fábrica). */
class DeliveryGateProfile extends Model
{
    use BelongsToOrg;

    protected $fillable = ['risk_level', 'control', 'required'];

    protected function casts(): array
    {
        return ['required' => 'boolean'];
    }
}
