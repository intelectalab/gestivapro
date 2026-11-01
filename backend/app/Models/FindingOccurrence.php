<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** En qué escaneo y con qué motor se vio un hallazgo. */
class FindingOccurrence extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['finding_id', 'job_id', 'engine', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(Finding::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ScanJob::class, 'job_id');
    }
}
