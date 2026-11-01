<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un aviso para una persona (campana y, según sus preferencias, correo). */
class Notice extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['user_id', 'kind', 'subject_key', 'title', 'link', 'project_id', 'urgent', 'read_at', 'emailed_at', 'email_skipped', 'created_at'];

    protected function casts(): array
    {
        return ['urgent' => 'boolean', 'email_skipped' => 'boolean', 'read_at' => 'datetime', 'emailed_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
