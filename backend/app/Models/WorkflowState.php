<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Estado (columna) del flujo de un proyecto. */
class WorkflowState extends Model
{
    use BelongsToOrg;

    public const CATEGORIES = ['pendiente', 'en_curso', 'terminado'];

    protected $fillable = ['project_id', 'name', 'category', 'wip_limit', 'allowed_role_keys', 'position'];

    protected function casts(): array
    {
        return ['allowed_role_keys' => 'array'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
