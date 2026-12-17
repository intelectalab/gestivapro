<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S46 (KIT-01, KIT-02): una importación del backlog de un kit en un proyecto. */
class KitImport extends Model
{
    use BelongsToOrg;

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'user_id', 'file_name', 'sha256', 'kit_version', 'counts', 'report'];

    protected function casts(): array
    {
        return ['counts' => 'array', 'report' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
