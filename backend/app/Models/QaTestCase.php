<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S29 (PRU-01): caso de prueba ligado a una incidencia y a uno de sus criterios. Automático (JUnit) o manual. */
class QaTestCase extends Model
{
    use BelongsToOrg;

    protected $table = 'test_cases';

    protected $fillable = ['project_id', 'issue_id', 'criterion_id', 'title', 'kind', 'match_name', 'steps', 'expected', 'status', 'origin', 'created_by', 'approved_by'];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function criterion(): BelongsTo
    {
        return $this->belongsTo(AcceptanceCriterion::class, 'criterion_id');
    }
}
