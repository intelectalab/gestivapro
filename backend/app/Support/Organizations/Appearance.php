<?php

namespace App\Support\Organizations;

use App\Models\OrgSetting;
use App\Support\Tenancy\OrgContext;

/**
 * Apariencia que ve la gente de una organización: nombre, colores, pantalla de ingreso,
 * pie y etiquetas. Lo que la organización no eligió sale de los valores de fábrica.
 */
class Appearance
{
    public const DEFAULTS = [
        'product_name' => 'TaskFlow Audit',
        'display_name' => 'Proyectos',
        'primary' => '#0A3A73',
        'accent' => '#F4B400',
        'theme' => 'claro',
        'logo_url' => null,
        'login_title' => 'Gestión de proyectos de software',
        'login_text' => 'Gestión de proyectos de software con seguridad, Estándar mínimo de entrega y auditorías.',
        'footer' => null,
        'labels' => [],
    ];

    public function __construct(private readonly OrgContext $context) {}

    /** @return array<string, mixed> */
    public function current(): array
    {
        if (! $this->context->hasOrg()) {
            return self::DEFAULTS;
        }

        $stored = OrgSetting::where('key', 'appearance')->value('value') ?? [];

        return array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }
}
