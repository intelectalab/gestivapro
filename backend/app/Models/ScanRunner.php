<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Runner que ejecuta los escáneres. Sin organización = de la plataforma (atiende a todas);
 * con organización = solo trabajos de esa organización. Se autentica con su token (solo se guarda el hash).
 * No usa el filtro por organización: se consulta como sistema desde la API de runners y la Plataforma.
 */
class ScanRunner extends Model
{
    public const KINDS = ['codigo', 'dast', 'nube', 'ia', 'serv']; // S34: «ia» corre promptfoo contra apps con IA; D-SRV-7: «serv» (servidores) corre naabu y Nuclei; la columna es de 6 letras

    /** Motores que corre cada clase de runner. */
    public const ENGINES = ['codigo' => ['opengrep', 'gitleaks', 'trivy', 'syft'], 'dast' => ['zap'], 'nube' => ['prowler'], 'ia' => ['promptfoo'], 'serv' => ['naabu', 'nuclei']];

    protected $fillable = ['org_id', 'name', 'kind', 'prefix', 'token_hash', 'status', 'version', 'last_seen_at', 'last_ip', 'created_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'activo';
    }
}
