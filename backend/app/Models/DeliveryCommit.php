<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S28: cada commit que recibió un expediente (historial: no se borra). */
class DeliveryCommit extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['delivery_id', 'head_sha', 'tested_sha', 'source'];
}
