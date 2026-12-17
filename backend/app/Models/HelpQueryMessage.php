<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S48 (AYU-03): un mensaje del hilo: la pregunta, la respuesta de una persona o lo que dijo la ayuda antes. */
class HelpQueryMessage extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['query_id', 'user_id', 'kind', 'body'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
