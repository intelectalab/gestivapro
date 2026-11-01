<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use App\Support\Trash\RecordsDeleter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Incidencia (historia, tarea, bug…) de un proyecto. Su clave es «CLAVE-número», por ejemplo PCL-87. */
class Issue extends Model
{
    use BelongsToOrg, RecordsDeleter, SoftDeletes;

    public const PRIORITIES = ['critica', 'alta', 'media', 'baja'];

    protected $fillable = ['project_id', 'number', 'type_id', 'title', 'description', 'acceptance_criteria', 'status_id', 'priority', 'assignee_id', 'reporter_id', 'sprint_id', 'parent_id', 'component_id', 'points', 'due_on', 'custom_values', 'rank', 'version_id', 'start_on', 'estimate_hours'];

    protected function casts(): array
    {
        return [
            'acceptance_criteria' => 'array',
            'custom_values' => 'array',
            'due_on' => 'date',
            'start_on' => 'date',
            'estimate_hours' => 'float',
            'approved_at' => 'datetime',
            'resolved_at' => 'datetime',
            'rank' => 'float',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(IssueType::class, 'type_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(WorkflowState::class, 'status_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'parent_id');
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(Issue::class, 'parent_id')->orderBy('number');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class, 'issue_labels')->withPivot('org_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(IssueComment::class)->orderBy('id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    /** Requisitos (incidencias de tipo Requisito) que esta incidencia cubre. */
    public function requirements(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_requirements', 'issue_id', 'requirement_id')->withPivot('org_id');
    }

    /** Incidencias que cubren este requisito. */
    public function coveredBy(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_requirements', 'requirement_id', 'issue_id')->withPivot('org_id');
    }

    public function codeLinks(): HasMany
    {
        return $this->hasMany(IssueCodeLink::class);
    }

    public function key(): string
    {
        return $this->project->key.'-'.$this->number;
    }

    /** Todos los criterios de aceptación marcados (sin criterios = cumplido). */
    public function criteriaMet(): bool
    {
        return collect($this->acceptance_criteria ?? [])->every(fn (array $c): bool => (bool) ($c['done'] ?? false));
    }
}
