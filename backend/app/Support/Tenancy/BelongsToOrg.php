<?php

namespace App\Support\Tenancy;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Para todo modelo que pertenece a una organización: aplica el filtro y llena
 * org_id al crear. Nadie puede crear un registro para otra organización que no
 * sea la del contexto (salvo el sistema).
 */
trait BelongsToOrg
{
    protected static function bootBelongsToOrg(): void
    {
        static::addGlobalScope(new OrgScope);

        static::creating(function (Model $model) {
            $context = app(OrgContext::class);

            if ($context->isSystem()) {
                if (empty($model->org_id)) {
                    throw new LogicException('Falta org_id al crear '.$model::class.' como sistema.');
                }

                return;
            }

            if (! $context->hasOrg()) {
                throw new LogicException('No se puede crear '.$model::class.' sin una organización en el contexto.');
            }

            if (! empty($model->org_id) && $model->org_id !== $context->orgId()) {
                throw new LogicException('No se puede crear un registro para otra organización.');
            }

            $model->org_id = $context->orgId();
        });

        static::updating(function (Model $model) {
            if ($model->isDirty('org_id') && ! app(OrgContext::class)->isSystem()) {
                throw new LogicException('Un registro no puede cambiar de organización.');
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }
}
