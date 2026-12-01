<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/**
 * S39-1 · IA revisora de la organización (Configuración › IA › IA revisoras). En cada análisis la persona elige cuáles
 * usar; cada una opina sobre lo que encontró el supervisor con el mismo material. La clave se guarda cifrada y nunca
 * se devuelve; sin la política de datos aceptada no se usa.
 */
class AiReviewer extends Model
{
    use BelongsToOrg;

    /** Hasta cuántas puede registrar una organización y cuántas se pueden elegir por análisis. */
    public const MAX = 8;

    public const MAX_PER_RUN = 4;

    protected $table = 'ai_security_providers';

    protected $fillable = ['name', 'provider', 'model', 'base_url', 'is_local', 'api_key_encrypted', 'enabled', 'retention_note'];

    protected $hidden = ['api_key_encrypted'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'is_local' => 'boolean', 'policy_accepted_at' => 'datetime'];
    }

    /** Lista para usarse: encendida, con proveedor, modelo, clave (o local) y la política de datos aceptada. */
    public function ready(): bool
    {
        return $this->enabled && $this->provider && $this->model && ($this->api_key_encrypted || $this->is_local) && $this->policy_accepted_at !== null;
    }

    /** La misma forma que un proveedor por uso, para llamar a la IA y registrar el consumo con el código ya probado (no se guarda). */
    public function asProvider(): AiProvider
    {
        $provider = new AiProvider;
        $provider->forceFill(['provider' => $this->provider, 'model' => $this->model, 'base_url' => $this->base_url, 'is_local' => (bool) $this->is_local,
            'api_key_encrypted' => $this->api_key_encrypted, 'enabled' => true, 'policy_accepted_at' => $this->policy_accepted_at]);

        return $provider;
    }

    /** @return array{id: int, name: string, provider: string, model: string} */
    public function label(): array
    {
        return ['id' => $this->id, 'name' => (string) $this->name, 'provider' => (string) $this->provider, 'model' => (string) $this->model];
    }
}
