<?php

namespace Tests\Feature;

use App\Models\ErrorEvent;
use App\Support\Ops\ApiErrors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * Mensajes de error en español y con qué hacer: los que Laravel escribe solo (en inglés) se cambian,
 * los propios del sistema se respetan y una falla del servidor lleva el mismo código que Errores recientes.
 */
class ApiErrorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_session_it_says_the_session_ended(): void
    {
        $this->getJson('/api/proyectos')->assertUnauthorized()->assertExactJson(['message' => ApiErrors::MESSAGES[401]]);
    }

    public function test_an_unknown_address_and_a_wrong_method_are_explained_in_spanish(): void
    {
        $this->getJson('/api/no-existe')->assertNotFound()->assertExactJson(['message' => ApiErrors::MESSAGES[404]]);
        $this->deleteJson('/api/salud')->assertStatus(405)->assertExactJson(['message' => ApiErrors::MESSAGES[405]]);
    }

    public function test_messages_written_by_the_system_are_kept(): void
    {
        Route::get('/api/prueba-propio', fn () => abort(404, 'No encontramos ese proyecto.'));
        Route::get('/api/prueba-sin-texto', fn () => abort(403));

        $this->getJson('/api/prueba-propio')->assertNotFound()->assertExactJson(['message' => 'No encontramos ese proyecto.']);
        $this->getJson('/api/prueba-sin-texto')->assertForbidden()->assertExactJson(['message' => ApiErrors::MESSAGES[403]]);
    }

    public function test_a_server_failure_gives_a_reference_that_matches_recent_errors(): void
    {
        config(['app.debug' => false]);
        Route::get('/api/prueba-falla', fn () => throw new RuntimeException('Algo interno con la clave secreta'));

        $response = $this->getJson('/api/prueba-falla')->assertStatus(500);

        $reference = $response->json('reference');
        $this->assertMatchesRegularExpression('/^E-[0-9A-F]{6}$/', $reference);
        $this->assertStringContainsString("avisa a soporte con el código {$reference}", $response->json('message'));
        $this->assertStringNotContainsString('secreta', $response->getContent());
        $this->assertStringStartsWith(strtolower(substr($reference, 2)), ErrorEvent::firstOrFail()->hash);
    }
}
