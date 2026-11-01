<?php

namespace App\Models;

use App\Support\Tenancy\SharedCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Control (requisito) de una norma. En ASVS lleva el nivel mínimo en que se exige. */
class AuditControl extends Model
{
    use SharedCatalog;

    public $timestamps = false;

    protected $fillable = ['standard_id', 'code', 'chapter', 'title', 'level', 'dimension', 'sort'];

    public function standard(): BelongsTo
    {
        return $this->belongsTo(AuditStandard::class, 'standard_id');
    }
}
