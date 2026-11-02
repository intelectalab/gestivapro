<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Plan de la plataforma (S14-3): precio con IGV, límites (nulo = sin límite) y módulos incluidos. */
class Plan extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public const LIMITS = ['users' => 'Usuarios', 'projects' => 'Proyectos', 'assets' => 'Activos', 'scan_minutes' => 'Minutos de escaneo', 'storage_gb' => 'Almacenamiento'];

    public const FEATURES = ['audits' => 'Auditorías con informe QR', 'portal' => 'Portal del cliente', 'coverage' => 'Cobertura ampliada (API, móvil, datos personales)', 'cloud' => 'Escaneo de nube'];

    protected $fillable = ['key', 'name', 'price_month', 'price_year', 'limits', 'features', 'public', 'sort'];

    protected function casts(): array
    {
        return ['limits' => 'array', 'features' => 'array', 'public' => 'boolean', 'price_month' => 'decimal:2', 'price_year' => 'decimal:2'];
    }

    public function price(string $cycle): ?string
    {
        return $cycle === 'anual' ? $this->price_year : $this->price_month;
    }

    public function limit(string $resource): ?int
    {
        $value = $this->limits[$resource] ?? null;

        return $value === null ? null : (int) $value;
    }

    public function includes(string $feature): bool
    {
        return (bool) ($this->features[$feature] ?? false);
    }
}
