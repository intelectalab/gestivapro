<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Segundo factor de una persona: clave TOTP cifrada y hashes de los códigos de recuperación. */
class UserMfa extends Model
{
    protected $table = 'user_mfa';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['user_id', 'secret_encrypted', 'recovery_codes', 'enabled_at', 'last_used_at', 'last_used_step'];

    protected $hidden = ['secret_encrypted', 'recovery_codes'];

    protected function casts(): array
    {
        return [
            'secret_encrypted' => 'encrypted',
            'recovery_codes' => 'array',
            'enabled_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }
}
