<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Un nombre de ruta repetido rompe `php artisan route:cache` al publicar (pasó en el despliegue de S26–S35,
 * con api.org.ai en S12 y S30). Esta prueba lo detecta antes.
 */
class RouteNamesTest extends TestCase
{
    public function test_route_names_are_unique(): void
    {
        $names = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($name = $route->getName()) {
                $names[$name][] = implode('|', $route->methods()).' '.$route->uri();
            }
        }
        $repeated = array_filter($names, fn (array $uris) => count($uris) > 1);

        $this->assertSame([], $repeated, 'Nombres de ruta repetidos: '.json_encode($repeated, JSON_UNESCAPED_SLASHES));
    }
}
