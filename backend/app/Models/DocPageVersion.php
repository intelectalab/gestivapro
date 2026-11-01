<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Versión guardada de una página de documentación. */
class DocPageVersion extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['page_id', 'version', 'title', 'body', 'user_id', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
