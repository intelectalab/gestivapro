<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S28 (ENT-01): incidencia que cierra un expediente (por su clave en el título o la rama, o a mano). */
class DeliveryTask extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['delivery_id', 'issue_id', 'linked_by', 'user_id'];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
