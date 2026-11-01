<?php

namespace App\Http\Middleware;

use App\Models\Membership;
use App\Models\Organization;
use App\Support\Tenancy\OrgContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pone en el contexto la organización elegida en la sesión, solo si la persona sigue siendo
 * miembro activo y la organización está activa. Cambiar el valor de la sesión no da acceso a nada.
 */
class ResolveOrganization
{
    public function __construct(private readonly OrgContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Una cuenta suspendida o borrada pierde la sesión en el siguiente pedido.
        if ($user && ! $user->isActive()) {
            auth()->guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
            }

            return response()->json(['message' => 'Tu cuenta está suspendida.'], 401);
        }

        $orgId = $request->hasSession() ? $request->session()->get('org_id') : null;

        if ($user && is_string($orgId)) {
            $valid = $this->context->runAsSystem(fn () => Organization::where('id', $orgId)->where('status', 'activa')->exists()
                && Membership::where('org_id', $orgId)->where('user_id', $user->id)->where('status', 'activa')->exists());

            if ($valid) {
                $this->context->setOrg($orgId);
            } else {
                $request->session()->forget('org_id');
            }
        }

        return $next($request);
    }
}
