<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use App\Support\Trash\RecordsDeleter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Página de documentación del proyecto (texto con formato sencillo y diagramas Mermaid), con historial. */
class DocPage extends Model
{
    use BelongsToOrg, RecordsDeleter, SoftDeletes;

    protected $fillable = ['project_id', 'title', 'body', 'template', 'version', 'updated_by'];

    protected function casts(): array
    {
        return [];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
