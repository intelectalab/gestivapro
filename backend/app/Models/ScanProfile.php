<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Perfil de escaneo de un activo: motores, frecuencia, tiempo máximo y modo de ZAP. */
class ScanProfile extends Model
{
    use BelongsToOrg;

    public const ENGINES = ['opengrep', 'gitleaks', 'trivy', 'syft', 'zap'];

    protected $fillable = ['asset_id', 'engines', 'schedule', 'run_hour', 'run_weekday', 'timeout_min', 'zap_mode', 'last_run_at'];

    protected function casts(): array
    {
        return ['engines' => 'array', 'last_run_at' => 'datetime'];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SecAsset::class, 'asset_id');
    }
}
