<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use App\Support\Trash\RecordsDeleter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Proyecto de una organización. Se busca por su clave (PCL, ERP…) en las direcciones.
 * Archivado = solo lectura.
 */
class Project extends Model
{
    use BelongsToOrg, RecordsDeleter, SoftDeletes;

    public const METHODOLOGIES = ['scrum', 'kanban', 'cascada'];

    public const LIFECYCLES = ['agil', 'cascada', 'devops', 'hibrido'];

    public const VISIBILITIES = ['privado', 'organizacion', 'equipo'];

    public const STATUSES = ['activo', 'pausado', 'finalizado', 'archivado'];

    public const CATEGORIES = ['cliente', 'generico', 'sin_cliente'];

    protected $fillable = ['key', 'name', 'description', 'methodology', 'lifecycle', 'sprint_days', 'visibility', 'status', 'category', 'client_name', 'require_acceptance', 'apply_delivery_standard', 'lead_id', 'created_by', 'lifecycle_block', 'block_closing_blocked'];

    protected function casts(): array
    {
        return ['require_acceptance' => 'boolean', 'apply_delivery_standard' => 'boolean', 'lifecycle_block' => 'boolean'];
    }

    public function getRouteKeyName(): string
    {
        return 'key';
    }

    public function isArchived(): bool
    {
        return $this->status === 'archivado';
    }

    public function usesSprints(): bool
    {
        return $this->methodology === 'scrum';
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function states(): HasMany
    {
        return $this->hasMany(WorkflowState::class)->orderBy('position');
    }

    public function transitions(): HasMany
    {
        return $this->hasMany(WorkflowTransition::class);
    }

    public function labels(): HasMany
    {
        return $this->hasMany(Label::class)->orderBy('name');
    }

    public function components(): HasMany
    {
        return $this->hasMany(Component::class)->orderBy('name');
    }

    public function fields(): HasMany
    {
        return $this->hasMany(CustomField::class)->orderBy('position');
    }

    public function sprints(): HasMany
    {
        return $this->hasMany(Sprint::class)->orderBy('id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function repository(): HasOne
    {
        return $this->hasOne(Repository::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(Version::class);
    }

    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class)->orderBy('position');
    }

    public function phases(): HasMany
    {
        return $this->hasMany(LifecyclePhase::class)->orderBy('position');
    }
}
