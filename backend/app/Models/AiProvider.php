<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S30 (SUP-01): proveedor de IA de la organización para un uso: asistente, supervisor, pruebas o (S38-1) segundo revisor. */
class AiProvider extends Model
{
    use BelongsToOrg;

    public const USAGES = ['asistente' => 'Asistente de hallazgos', 'supervisor' => 'Supervisor de pull requests', 'pruebas' => 'Propuestas de casos de prueba', 'revisor' => 'Segundo revisor (verificación cruzada)'];

    protected $fillable = ['usage', 'enabled', 'provider', 'model', 'base_url', 'is_local', 'api_key_encrypted', 'daily_limit', 'retention_note', 'policy_accepted_at', 'policy_accepted_by'];

    protected $hidden = ['api_key_encrypted'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'is_local' => 'boolean', 'policy_accepted_at' => 'datetime'];
    }

    /** Listo para usarse: encendido, con proveedor, modelo y clave (o local). */
    public function ready(): bool
    {
        return $this->enabled && $this->provider && $this->model && ($this->api_key_encrypted || $this->is_local);
    }
}
