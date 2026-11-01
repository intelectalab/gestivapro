<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Para catálogos con filas de fábrica (org_id nulo, las ve toda organización) y filas propias de
 * cada organización (S11: normas y controles). Al crear desde una organización se le pone la suya;
 * las de fábrica solo las crea el sistema.
 */
trait SharedCatalog
{
    protected static function bootSharedCatalog(): void
    {
        static::addGlobalScope('shared_catalog', function (Builder $builder) {
            $context = app(OrgContext::class);
            if ($context->isSystem()) {
                return;
            }
            $column = $builder->getModel()->qualifyColumn('org_id');
            $context->hasOrg()
                ? $builder->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, $context->orgId()))
                : $builder->whereNull($column);
        });

        static::creating(function (Model $model) {
            $context = app(OrgContext::class);
            if ($context->isSystem()) {
                return;
            }
            if (! $context->hasOrg()) {
                throw new LogicException('No se puede crear '.$model::class.' sin una organización en el contexto.');
            }
            $model->org_id = $context->orgId();
        });

        static::updating(function (Model $model) {
            if (! app(OrgContext::class)->isSystem() && ($model->isDirty('org_id') || $model->getOriginal('org_id') === null)) {
                throw new LogicException('Las normas de fábrica no se cambian.');
            }
        });
    }

    public function isFactory(): bool
    {
        return $this->org_id === null;
    }
}
