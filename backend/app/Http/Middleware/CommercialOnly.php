<?php

namespace App\Http\Middleware;

use App\Support\Ops\PlatformMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * S46 (OPI-01) · Registro, prueba gratuita, plan y pagos, cobros, negocio y textos legales del registro: en
 * modo interna responden 404 aunque se llamen directo (RN-238). Sus datos no se tocan.
 */
class CommercialOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (PlatformMode::isInternal()) {
            return response()->json(['message' => 'Esta dirección no existe.'], 404);
        }

        return $next($request);
    }
}
