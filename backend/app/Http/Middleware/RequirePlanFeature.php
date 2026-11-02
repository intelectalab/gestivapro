<?php

namespace App\Http\Middleware;

use App\Support\Billing\PlanLimits;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * S14-3 · Módulo incluido en el plan (uso en rutas: plan:audits, plan:portal). Lo ya emitido sigue
 * verificándose en público aunque el plan cambie: esta revisión solo va en las rutas con sesión.
 */
class RequirePlanFeature
{
    public function __construct(private readonly PlanLimits $limits) {}

    /** Con «write» (plan:audits,write) se puede seguir viendo lo que ya existe tras bajar de plan; solo se bloquea crear y cambiar. */
    public function handle(Request $request, Closure $next, string $feature, ?string $mode = null): Response
    {
        if ($mode !== 'write' || ! $request->isMethodSafe()) {
            $this->limits->assertAllows($feature);
        }

        return $next($request);
    }
}
