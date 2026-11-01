<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Filtro automático por organización en toda consulta de un modelo con org_id. */
class OrgScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(OrgContext::class);

        if ($context->isSystem()) {
            return;
        }

        if ($context->hasOrg()) {
            $builder->where($model->qualifyColumn('org_id'), $context->orgId());

            return;
        }

        // Sin organización resuelta no se expone ningún dato.
        $builder->whereRaw('1 = 0');
    }
}
