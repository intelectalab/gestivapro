<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un punto del Estándar mínimo marcado a mano, con su evidencia, para una versión. */
class DeliveryCheck extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'version_id', 'code', 'result', 'evidence', 'link', 'file_path', 'file_name', 'file_sha256', 'checked_by', 'checked_at'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
