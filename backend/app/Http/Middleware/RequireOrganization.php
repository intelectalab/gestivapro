<?php

namespace App\Http\Middleware;

use App\Support\Auth\Access;
use App\Support\Tenancy\OrgContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige una organización elegida y, si se indica, un permiso de organización.
 * Uso en rutas: org o org:users_manage.
 */
class RequireOrganization
{
    public function __construct(private readonly OrgContext $context, private readonly Access $access) {}

    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        if (! $this->context->hasOrg()) {
            return response()->json(['message' => 'Elige una organización para continuar.', 'code' => 'org_required'], 409);
        }

        if ($permission !== null && ! $this->access->can($request->user(), $permission)) {
            return response()->json(['message' => 'No tienes permiso para hacer esto.'], 403);
        }

        return $next($request);
    }
}
