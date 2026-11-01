<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una línea del historial de un hallazgo (quién hizo qué y cuándo). */
class FindingEvent extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['finding_id', 'user_id', 'text', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
