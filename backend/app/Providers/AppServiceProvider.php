<?php

namespace App\Providers;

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
    }
}
