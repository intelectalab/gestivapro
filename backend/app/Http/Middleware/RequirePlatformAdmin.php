<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\OrgContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Solo el superadministrador. Sus consultas ven todas las organizaciones (modo sistema). */
class RequirePlatformAdmin
{
    public function __construct(private readonly OrgContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_platform_admin) {
            return response()->json(['message' => 'No tienes permiso para hacer esto.'], 403);
        }

        return $this->context->runAsSystem(fn () => $next($request));
    }
}
