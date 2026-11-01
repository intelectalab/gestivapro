<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Persona. Puede pertenecer a varias organizaciones (memberships); el superadministrador
 * (is_platform_admin) administra toda la instalación.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /** Valores por defecto (los mismos de la base), para que el modelo recién creado ya los tenga. */
    protected $attributes = ['status' => 'activo', 'theme' => 'auto'];

    protected $fillable = ['name', 'email', 'password', 'theme'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_changed_at' => 'datetime',
            'is_platform_admin' => 'boolean',
            'must_change_password' => 'boolean',
            'mfa_required' => 'boolean',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /** Las membresías se leen sin el filtro de organización: son las de esta persona en todas. */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class)->withoutGlobalScopes();
    }

    public function mfa(): HasOne
    {
        return $this->hasOne(UserMfa::class);
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa()->whereNotNull('enabled_at')->exists();
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function isActive(): bool
    {
        return $this->status === 'activo';
    }
}
