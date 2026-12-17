<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** S48 (AYU-03): una consulta a los responsables de la organización, con su hilo. */
class HelpQuery extends Model
{
    use BelongsToOrg;

    public const STATUSES = ['pendiente' => 'Pendiente', 'respondida' => 'Respondida', 'cerrada' => 'Cerrada'];

    protected $fillable = ['user_id', 'project_id', 'subject', 'screen_path', 'screen_title', 'status', 'missing_help', 'answered_by', 'answered_at', 'closed_at'];

    protected function casts(): array
    {
        return ['missing_help' => 'boolean', 'answered_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(HelpQueryMessage::class, 'query_id')->orderBy('id');
    }
}
