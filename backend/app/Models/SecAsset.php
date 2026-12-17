<?php

namespace App\Models;

use App\Support\Delivery\DeliverySettings;
use App\Support\Ops\PlatformMode;
use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Activo de seguridad de un proyecto: repositorio, dirección web (DAST), imagen de contenedor, archivo ZIP o servidor. */
class SecAsset extends Model
{
    use BelongsToOrg;

    public const KINDS = ['repo', 'url', 'image', 'zip', 'api', 'movil', 'nube', 'servidor'];

    /** Los que se prueban en vivo contra un servidor: necesitan la carta de autorización (S4-3, S13-1, D-SRV-4). */
    public const NEEDS_LETTER = ['url', 'api', 'servidor'];

    /** Los que revisa ZAP (sitios y API); el servidor lo revisa el runner «servidores». */
    public const WEB = ['url', 'api'];

    /** Los que llevan un archivo subido: ZIP del código, definición OpenAPI o APK/IPA. */
    public const WITH_FILE = ['zip', 'api', 'movil'];

    public const CRITICALITIES = ['critica', 'alta', 'media', 'baja'];

    public const ENVIRONMENTS = ['desarrollo', 'qa', 'preproduccion', 'produccion'];

    /** Un activo nuevo está activo (igual que en la base), también antes de volver a leerlo. */
    protected $attributes = ['active' => true];

    protected $fillable = ['project_id', 'kind', 'name', 'ref', 'branch', 'criticality', 'environment', 'auth_path', 'auth_sha256', 'auth_expires_on', 'auth_uploaded_by', 'auth_uploaded_at', 'file_path', 'file_sha256', 'file_bytes', 'active', 'created_by', 'meta'];

    protected $hidden = ['auth_path', 'file_path', 'secret_encrypted'];

    protected function casts(): array
    {
        return ['auth_expires_on' => 'date', 'auth_uploaded_at' => 'datetime', 'active' => 'boolean', 'meta' => 'array', 'domain_verified_at' => 'datetime', 'domain_checked_at' => 'datetime', 'domain_grace_until' => 'date'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(ScanJob::class, 'asset_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class, 'asset_id');
    }

    /**
     * Dirección con la que se revisa si es pública y se verifica: la del sitio o la API, o https://NOMBRE de un servidor
     * (su referencia es un nombre o una IP, D-SRV-1).
     */
    public function targetUrl(): string
    {
        if ($this->kind !== 'servidor') {
            return (string) $this->ref;
        }
        $host = trim((string) $this->ref, '[]');

        return 'https://'.(filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$host}]" : $host);
    }

    /** D-CARTA-2 · ¿La organización pide la carta? Lo elige el Administrador; si no eligió, según el modo de la plataforma. */
    public function letterRequired(): bool
    {
        $choice = DeliverySettings::forOrg((string) $this->org_id)['require_letter'] ?? null;

        return $choice === null ? ! PlatformMode::isInternal() : (bool) $choice;
    }

    /** D-CARTA-1 · Se puede revisar en cuanto a la carta: no la necesita, no se pide o está vigente. */
    public function letterOk(): bool
    {
        return ! in_array($this->kind, self::NEEDS_LETTER, true) || ! $this->letterRequired() || $this->authorizationValid();
    }

    /** Una dirección web solo se escanea con ZAP si tiene carta de autorización vigente. */
    public function authorizationValid(): bool
    {
        return in_array($this->kind, self::NEEDS_LETTER, true) && $this->auth_path !== null && $this->auth_expires_on !== null && ! $this->auth_expires_on->isPast();
    }

    public function profile(): HasOne
    {
        return $this->hasOne(ScanProfile::class, 'asset_id');
    }
}
