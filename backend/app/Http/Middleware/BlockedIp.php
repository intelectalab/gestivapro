<?php

namespace App\Http\Middleware;

use App\Support\Ops\Incidents;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Corta las peticiones de una IP bloqueada a mano por el superadministrador (S9-5). La salud sigue respondiendo. */
class BlockedIp
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/salud')) {
            return $next($request);
        }
        if (Incidents::blocked($request->ip())) {
            return response()->json(['message' => 'El acceso desde tu red está bloqueado. Si crees que es un error, escribe al soporte.'], 403);
        }

        return $next($request);
    }
}
