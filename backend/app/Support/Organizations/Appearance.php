<?php

namespace App\Support\Organizations;

use App\Models\Organization;
use App\Models\OrgSetting;
use App\Support\Billing\PlanLimits;
use App\Support\Ops\PlatformMode;
use App\Support\Tenancy\OrgContext;

/**
 * Apariencia que ve la gente de una organización: nombre, logo, colores, tema, pantalla de
 * ingreso, pie, etiquetas y módulos. Lo que no eligió sale de los valores de fábrica.
 */
class Appearance
{
    public const DEFAULTS = [
        'product_name' => 'GestivaPro',
        'display_name' => 'GestivaPro',
        'primary' => '#1D4F91',
        'accent' => '#D97706',
        'theme' => 'claro',
        'logo_url' => null,
        'favicon_url' => null,
        'login_title' => 'Software que llega a Producción revisado',
        'login_text' => 'Proyectos, escaneos de seguridad, Estándar mínimo de entrega y auditorías con informe verificable, en un solo lugar.',
        'login_background_url' => null,
        'footer' => null,
        'labels' => [],
        'modules' => [],
    ];

    /** Lo que la organización puede guardar (el resto se calcula). */
    public const EDITABLE = ['display_name', 'primary', 'accent', 'theme', 'login_title', 'login_text', 'footer'];

    public function __construct(private readonly OrgContext $context) {}

    /** @return array<string, mixed> */
    public function current(): array
    {
        if (! $this->context->hasOrg()) {
            return self::DEFAULTS + ['modules' => OrgSettings::DEFAULTS['modules'], 'platform_mode' => PlatformMode::mode()];
        }

        $rows = OrgSetting::whereIn('key', ['appearance', 'labels', 'modules'])->pluck('value', 'key');
        $stored = $rows['appearance'] ?? [];
        $orgId = $this->context->orgId();

        $data = array_merge(self::DEFAULTS, array_intersect_key($stored, array_flip(self::EDITABLE)));
        $data['primary'] = BrandColor::readable($data['primary']);
        $data['logo_url'] = ! empty($stored['logo_path']) ? url("/api/organizaciones/{$orgId}/logo").'?v='.substr(md5($stored['logo_path']), 0, 8) : null;
        $data['favicon_url'] = ! empty($stored['favicon_path']) ? url("/api/organizaciones/{$orgId}/favicon").'?v='.substr(md5($stored['favicon_path']), 0, 8) : null;
        $data['login_background_url'] = ! empty($stored['fondo_path']) ? url("/api/organizaciones/{$orgId}/fondo").'?v='.substr(md5($stored['fondo_path']), 0, 8) : null;
        $data['labels'] = $rows['labels'] ?? [];
        $data['modules'] = array_merge(OrgSettings::DEFAULTS['modules'], $rows['modules'] ?? []);
        $org = Organization::find($orgId);
        $data['org_kind'] = $org?->kind;
        // S46 (OPI-01): «Plan y pagos» solo existe para quien paga (nunca en modo interna ni en la organización interna).
        $data['platform_mode'] = PlatformMode::mode();
        if (! $org?->isBilled()) {
            $data['modules']['billing'] = false;
        }
        // S14: el menú esconde lo que el plan no incluye y la barra avisa de la prueba o del solo lectura.
        if ($org) {
            $plan = app(PlanLimits::class)->planFor($org);
            $data['plan'] = [
                'name' => $plan->name, 'features' => $plan->features, 'state' => $org->billing_state, 'read_only' => $org->isReadOnly(),
                'trial_ends_on' => $org->billing_state === 'prueba' ? $org->trial_ends_on?->toDateString() : null,
                'past_due_since' => $org->billing_state === 'atrasada' ? $org->past_due_since?->toDateString() : null,
            ];
        }

        return $data;
    }
}
