<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S34b (LEC-03): una vez que un patrón volvió a aparecer, con proyecto, persona y origen. */
class DefectOccurrence extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['pattern_id', 'project_id', 'user_id', 'finding_id', 'issue_id', 'delivery_id', 'technology', 'detected_at'];

    protected function casts(): array
    {
        return ['detected_at' => 'datetime'];
    }
}
