<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use App\Support\Trash\RecordsDeleter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Archivo del proyecto o adjunto (de una incidencia o un hallazgo). Se guarda fuera de lo público y pasa por el antivirus. */
class ProjectFile extends Model
{
    use BelongsToOrg, RecordsDeleter, SoftDeletes;

    protected $table = 'files';

    protected $fillable = ['project_id', 'issue_id', 'finding_id', 'category', 'name', 'mime', 'kind', 'bytes', 'sha256', 'path', 'scan_status', 'scan_detail', 'scanned_at', 'source', 'uploaded_by'];

    protected function casts(): array
    {
        return ['scanned_at' => 'datetime', 'bytes' => 'integer'];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
