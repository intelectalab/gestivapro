<?php

use App\Http\Middleware\BlockedIp;
use App\Http\Middleware\CommercialOnly;
use App\Http\Middleware\EnsureAccountReady;
use App\Http\Middleware\ReadOnlyOrganization;
use App\Http\Middleware\RequireOrganization;
use App\Http\Middleware\RequirePlanFeature;
use App\Http\Middleware\RequirePlatformAdmin;
use App\Http\Middleware\ResetOrgContext;
use App\Http\Middleware\ResolveOrganization;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Ops\ApiErrors;
use App\Support\Ops\ErrorLog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->prepend(BlockedIp::class); // S9-5: IP bloqueadas a mano
        $middleware->prepend(ResetOrgContext::class);
        $middleware->statefulApi();
        // La organización se resuelve desde la sesión antes de buscar registros por id:
        // así un id de otra organización da «no encontrado».
        $middleware->api(append: [ResolveOrganization::class, ReadOnlyOrganization::class]);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: ResolveOrganization::class);
        // Sin sesión, la API responde 401 en vez de buscar una ruta «login» que no existe (descargas sin Accept JSON).
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/ingresar');
        $middleware->alias([
            'ready' => EnsureAccountReady::class,
            'org' => RequireOrganization::class,
            'platform' => RequirePlatformAdmin::class,
            'plan' => RequirePlanFeature::class, // S14-3: plan:audits, plan:portal
            'commercial' => CommercialOnly::class, // S46 (OPI-01): 404 en modo interna
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // S5 · Cada error reportado queda agrupado en Plataforma › Copias y salud (sin datos personales).
        $exceptions->report(fn (Throwable $e) => ErrorLog::capture($e));
        // Límite de pedidos: mensaje en español y cuánto esperar.
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->is('api/*') || $request->expectsJson()
            ? response()->json(['message' => 'Demasiados intentos. Espera '.max(1, (int) ceil(((int) ($e->getHeaders()['Retry-After'] ?? 60)) / 60)).' minuto(s) y vuelve a intentar.'], 429, $e->getHeaders())
            : null);
        // Un id que no existe (o es de otra organización) responde en español, sin nombrar el modelo.
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => ($request->is('api/*') || $request->expectsJson()) && $e->getPrevious() instanceof ModelNotFoundException
            ? response()->json(['message' => 'No encontramos lo que buscas.'], 404)
            : null);
        // Lo demás (sesión vencida, sin permiso, dirección inexistente, fallas del servidor…) en español y con qué hacer.
        $exceptions->render(fn (Throwable $e, Request $request) => ApiErrors::render($e, $request));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
