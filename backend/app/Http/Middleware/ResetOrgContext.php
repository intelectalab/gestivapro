<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\OrgContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cada pedido empieza sin organización (negado por defecto). La organización se
 * resuelve después, a partir de la sesión de la persona (S1).
 */
class ResetOrgContext
{
    public function __construct(private readonly OrgContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }
}
