<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/** S35 (SEC-21, RN-029): perfil de acceso de ZAP para un sitio, con hasta 3 usuarios de prueba cifrados. */
class ZapAuthProfile extends Model
{
    use BelongsToOrg;

    public const METHODS = ['form' => 'Formulario', 'json' => 'Inicio de sesión por JSON (API)', 'header' => 'Cabecera fija', 'cookie' => 'Cookie fija'];

    public const MAX_USERS = 3;

    protected $fillable = ['asset_id', 'enabled', 'method', 'login_url', 'login_body', 'logged_in_regex', 'logged_out_regex', 'check_path', 'exclude_paths', 'environment', 'updated_by'];

    protected $hidden = ['users_encrypted'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'exclude_paths' => 'array', 'tested_at' => 'datetime', 'active_authorized_until' => 'datetime'];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SecAsset::class, 'asset_id');
    }

    /** @return list<array{role: string, username?: string, password?: string, value?: string}> */
    public function users(): array
    {
        return $this->users_encrypted ? (json_decode(Crypt::decryptString($this->users_encrypted), true) ?: []) : [];
    }

    /** @param  list<array<string, string>>  $users */
    public function setUsers(array $users): void
    {
        $this->users_encrypted = Crypt::encryptString((string) json_encode(array_values($users)));
    }

    /** ¿Puede correr un escaneo activo ahora? En producción, solo con la autorización vigente del líder. */
    public function activeAllowed(): bool
    {
        return $this->environment !== 'produccion' || ($this->active_authorized_until && $this->active_authorized_until->isFuture());
    }

    /** Lo que ve la pantalla: los usuarios sin sus contraseñas ni valores. */
    public function publicUsers(): array
    {
        return array_map(fn (array $u) => ['role' => $u['role'] ?? '', 'username' => $u['username'] ?? null, 'has_secret' => ! empty($u['password']) || ! empty($u['value'])], $this->users());
    }
}
