<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Support\Tenancy\OrgContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * S14-2, S14-4, S14-6 · Cuenta en solo lectura (prueba vencida, pago atrasado más de 15 días o cuenta
 * cerrada): se puede ver y exportar todo, pero ningún pedido que cambie algo pasa, salvo pagar,
 * reactivar, exportar, la cuenta propia y los avisos.
 */
class ReadOnlyOrganization
{
    /** Rutas que siguen abiertas en solo lectura (por prefijo del nombre). */
    private const ALLOWED = ['api.billing.', 'api.auth.', 'api.account.', 'api.notices.', 'api.platform.'];

    public function __construct(private readonly OrgContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! $this->context->hasOrg() || Str::startsWith((string) $request->route()?->getName(), self::ALLOWED)) {
            return $next($request);
        }

        $orgId = $this->context->orgId();
        $org = $this->context->runAsSystem(fn () => Organization::find($orgId)); // en modo sistema orgId() es nulo: se lee antes
        if ($org?->isReadOnly()) {
            return response()->json([
                'message' => $org->billing_state === 'cerrada'
                    ? 'La cuenta está cerrada y en solo lectura. Un administrador puede reactivarla en «Plan y pagos».'
                    : 'La cuenta está en solo lectura porque no hay un pago vigente. Un administrador puede pagar en «Plan y pagos» y todo vuelve a funcionar.',
                'code' => 'read_only',
            ], 423);
        }

        return $next($request);
    }
}
