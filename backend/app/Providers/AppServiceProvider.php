<?php

namespace App\Providers;

use App\Models\Issue;
use App\Models\WorkflowState;
use App\Support\Delivery\Findings;
use App\Support\Tenancy\OrgContext;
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

        // S5-5: al terminar una incidencia vinculada a hallazgos, esos hallazgos pasan a «Corregido (por verificar)».
        Issue::updated(function (Issue $issue): void {
            if ($issue->wasChanged('status_id') && WorkflowState::whereKey($issue->status_id)->value('category') === 'terminado') {
                Findings::issueFinished($issue);
            }
        });
    }
}
