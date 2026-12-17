<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S28 (ENT-02): compuerta de entrega del proyecto (apagada de fábrica, D-18) y su nivel de riesgo. */
class ProjectDeliverySetting extends Model
{
    use BelongsToOrg;

    public const LEVELS = ['bajo' => 'Bajo', 'medio' => 'Medio', 'alto' => 'Alto', 'critico' => 'Crítico'];

    protected $fillable = ['project_id', 'gate_enabled', 'risk_level', 'sensitive_paths', 'generator_ai', 'generator_providers', 'generator_note', 'base_suite', 'updated_by'];

    protected function casts(): array
    {
        return ['gate_enabled' => 'boolean', 'sensitive_paths' => 'array', 'generator_providers' => 'array'];
    }
}
