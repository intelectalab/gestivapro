<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;

/**
 * Persona. Puede pertenecer a varias organizaciones (memberships); el superadministrador
 * (is_platform_admin) administra toda la instalación.
 *
 * Los datos de un superadministrador no se muestran a nadie más (ni a otro superadministrador): no
 * aparece en listas ni selectores (scope withoutPlatformAdmins) y, donde se ve quién hizo algo,
 * su nombre sale como «Superadministrador». Solo él ve su propio nombre.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /** Valores por defecto (los mismos de la base), para que el modelo recién creado ya los tenga. */
    protected $attributes = ['status' => 'activo', 'theme' => 'auto'];

    protected $fillable = ['name', 'email', 'password', 'theme'];

    protected $hidden = ['password', 'remember_token'];

    public const HIDDEN_NAME = 'Superadministrador';

    /** @var list<int>|null ids de los superadministradores (se vuelven a leer cada minuto o al cambiar uno) */
    private static ?array $platformAdminIds = null;

    private static int $platformAdminIdsAt = 0;

    protected static function booted(): void
    {
        static::saved(function (User $user): void {
            if ($user->is_platform_admin || $user->wasChanged('is_platform_admin')) {
                self::forgetPlatformAdmins();
            }
        });
    }

    /** @return list<int> */
    public static function platformAdminIds(): array
    {
        if (self::$platformAdminIds === null || time() - self::$platformAdminIdsAt > 60) {
            self::$platformAdminIds = static::withTrashed()->where('is_platform_admin', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
            self::$platformAdminIdsAt = time();
        }

        return self::$platformAdminIds;
    }

    public static function forgetPlatformAdmins(): void
    {
        self::$platformAdminIds = null;
    }

    /** Superadministrador que no es quien mira: sus datos no se muestran. */
    public function isHiddenPlatformAdmin(): bool
    {
        return $this->id !== null && Auth::id() !== $this->id && in_array((int) $this->id, self::platformAdminIds(), true);
    }

    /** El nombre que ven los demás: el real, o «Superadministrador» si es uno (salvo para sí mismo). */
    protected function name(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value !== null && $this->isHiddenPlatformAdmin() ? self::HIDDEN_NAME : $value);
    }

    /** Nombre para guardar copiado en un registro (despliegue, comentario, informe): lo verán otras personas. */
    public function publicName(): string
    {
        return $this->is_platform_admin ? self::HIDDEN_NAME : (string) $this->getRawOriginal('name');
    }

    /**
     * Para consultas directas a la base (sin el modelo): el nombre que se puede mostrar de users.
     * Quien mira (su id) ve su propio nombre.
     */
    public static function nameSql(?int $viewerId = null): string
    {
        $viewer = (int) ($viewerId ?? Auth::id() ?? 0);

        return "CASE WHEN users.is_platform_admin AND users.id <> {$viewer} THEN '".self::HIDDEN_NAME."' ELSE users.name END";
    }

    /** @param  Builder<User>  $query */
    public function scopeWithoutPlatformAdmins(Builder $query): void
    {
        $query->where('is_platform_admin', false);
    }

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
            'dashboard_prefs' => 'array',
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
