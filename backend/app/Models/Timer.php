<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Temporizador en marcha de una persona (uno a la vez). */
class Timer extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['user_id', 'issue_id', 'started_at'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime'];
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
