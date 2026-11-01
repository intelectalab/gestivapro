<?php

namespace App\Http\Middleware;

use App\Support\Auth\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Antes de usar el sistema, la persona debe cambiar su contraseña (si se lo exigen o venció)
 * y activar el segundo factor (si su rol lo exige). Mientras tanto solo puede hacer eso.
 */
class EnsureAccountReady
{
    public function __construct(private readonly Access $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $policy = $this->access->policyFor($user);

        $passwordExpired = $policy['expire_days'] > 0 && ($user->password_changed_at === null || $user->password_changed_at->lt(now()->subDays($policy['expire_days'])));

        if ($user->must_change_password || $passwordExpired) {
            return response()->json(['message' => 'Debes cambiar tu contraseña antes de continuar.', 'code' => 'password_change_required'], 403);
        }

        if ($policy['mfa_required'] && ! $user->hasMfaEnabled()) {
            return response()->json(['message' => 'Debes activar el segundo factor antes de continuar.', 'code' => 'mfa_setup_required'], 403);
        }

        return $next($request);
    }
}
