<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Campo personalizado de un proyecto, por tipo de incidencia. */
class CustomField extends Model
{
    use BelongsToOrg;

    public const TYPES = ['text', 'number', 'date', 'list', 'checkbox'];

    protected $fillable = ['project_id', 'name', 'type', 'options', 'issue_type_keys', 'required', 'position'];

    protected function casts(): array
    {
        return ['options' => 'array', 'issue_type_keys' => 'array', 'required' => 'boolean'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
