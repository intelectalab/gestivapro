<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** S33 (GAN-05, RN-136): foto del cronograma en un momento. No se edita nunca; solo se borra con motivo. */
class GanttBaseline extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'name', 'version_id', 'created_by'];

    public function items(): HasMany
    {
        return $this->hasMany(GanttBaselineItem::class, 'baseline_id');
    }
}
