<?php

namespace App\Providers;

use App\Models\Issue;
use App\Models\WorkflowState;
use App\Support\Delivery\Findings;
use App\Support\Lifecycle\LifecycleSummaryCache;
use App\Support\Mail\PlatformMail;
use App\Support\Tenancy\OrgContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(OrgContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // La sesión va por cookie. Los tokens «Bearer» que existen (CI y runners) los revisa su propio
        // controlador; Sanctum no debe tratarlos como tokens de API suyos.
        Sanctum::getAccessTokenFromRequestUsing(fn () => null);

        // S36 · D-36-4: cualquier cambio de un proyecto borra su resumen guardado del Ciclo de vida.
        Event::listen(['eloquent.saved: *', 'eloquent.deleted: *'], function (string $event, array $payload): void {
            if (($payload[0] ?? null) instanceof Model) {
                // Después de confirmar: si se borrara dentro de la transacción, una lectura paralela podría volver a guardar lo viejo.
                $model = $payload[0];
                DB::afterCommit(fn () => LifecycleSummaryCache::touched($model));
            }
        });

        // S15: en producción no se envía correo a dominios reservados que no existen (las cuentas de la
        // demostración usan @gsc.test): rebotarían y dañarían la reputación del remitente.
        if ($this->app->environment('production')) {
            Event::listen(MessageSending::class, function (MessageSending $event): ?bool {
                $real = array_filter($event->message->getTo(), fn ($a) => ! preg_match('/\.(test|invalid|example|localhost|local)$/i', $a->getAddress()));

                return $real === [] ? false : null;
            });
        }

        // C-2: el correo de Plataforma › Correo manda sobre el del .env. Se aplica al crear el gestor de correo,
        // así no se consulta la base en los pedidos que no envían correo. En pruebas lo prueba cada caso.
        if (! $this->app->environment('testing')) {
            $this->app->afterResolving('mail.manager', fn () => PlatformMail::apply());
        }
        // C-6: «último envío correcto» del correo general (no cuenta el SMTP propio de una organización ni «solo registrar»).
        Event::listen(MessageSent::class, function (MessageSent $event): void {
            if (($event->data['mailer'] ?? null) === 'smtp' && config('mail.default') === 'smtp') {
                PlatformMail::recordSent();
            }
        });

        // S7a-3: límites propios de los formularios por IP. Con «throttle:5,1» el contador de un visitante sin
        // sesión se compartía con todas las demás rutas limitadas desde la misma IP.
        RateLimiter::for('formulario-ver', fn (Request $request) => Limit::perMinute(60)->by('form-ver|'.$request->ip()));
        RateLimiter::for('formulario-enviar', fn (Request $request) => Limit::perMinute(5)->by('form-enviar|'.$request->ip()));
        // S26 (TEC-11): límites por persona en la API de las pantallas (más altos que los del kit, para no frenar
        // el uso normal) y por token en el CI y los runners (antes eran por IP: un runner detrás de una NAT compartida
        // le quitaba cupo a otro).
        RateLimiter::for('usuario', function (Request $request) {
            $who = $request->user()?->id ? 'u'.$request->user()->id : 'ip'.$request->ip();

            return in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
                ? Limit::perMinute(600)->by('lee|'.$who)
                : Limit::perMinute(120)->by('escribe|'.$who);
        });
        RateLimiter::for('ci', fn (Request $request) => $request->isMethod('GET')
            ? Limit::perMinute(120)->by('ci-lee|'.hash('sha256', (string) $request->bearerToken() ?: $request->ip()))
            : Limit::perMinute(30)->by('ci|'.hash('sha256', (string) $request->bearerToken() ?: $request->ip())));
        RateLimiter::for('dominio', fn (Request $request) => Limit::perMinute(10)->by('dominio|'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('runner', fn (Request $request) => Limit::perMinute(240)->by('runner|'.hash('sha256', (string) $request->bearerToken() ?: $request->ip())));
        // S11-5: la verificación pública de informes no sirve para probar códigos al azar.
        RateLimiter::for('verificar', fn (Request $request) => Limit::perMinute(20)->by('verificar|'.$request->ip()));

        // S5-5: al terminar una incidencia vinculada a hallazgos, esos hallazgos pasan a «Corregido (por verificar)».
        Issue::updated(function (Issue $issue): void {
            if ($issue->wasChanged('status_id') && WorkflowState::whereKey($issue->status_id)->value('category') === 'terminado') {
                Findings::issueFinished($issue);
            }
        });
    }
}
