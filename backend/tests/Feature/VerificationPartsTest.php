<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\AiVerification;
use App\Support\Ai\AiClient;
use App\Support\Ai\Verification;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * S51 (falla de Tecsur del 17/12/2026) · La revisión completa con archivos grandes: el servidor cuenta las partes igual que
 * el runner 1.3.0, que parte por líneas los archivos más grandes que una parte, y si una parte llega demasiado grande
 * (un runner viejo) el mensaje dice qué archivo la agrandó.
 */
class VerificationPartsTest extends TestCase
{
    public function test_large_files_count_as_several_parts_like_the_runner_splits_them(): void
    {
        // Antes un archivo de 149 KB contaba como 1 parte y el runner lo mandaba entero: el servidor lo rechazaba.
        $room = Verification::PART_CHARS - Verification::FRAGMENT_HEADER;
        $this->assertSame(3, Verification::countParts([['path' => 'rmd-api/app/InscriptionsAdminController.php', 'size' => 149_171]]));
        $this->assertSame(1, Verification::countParts([['path' => 'rmd-api/a.php', 'size' => 30_000], ['path' => 'rmd-api/b.php', 'size' => 20_000]]));
        // Uno chico, uno grande (cierra la parte del chico, 2 trozos llenos y el último sigue) y otro chico que entra con él.
        $this->assertSame(1 + 2 + 1, Verification::countParts([
            ['path' => 'rmd-api/a.php', 'size' => 10_000], ['path' => 'rmd-api/b.php', 'size' => 2 * $room + 5_000], ['path' => 'rmd-api/c.php', 'size' => 5_000],
        ]));
    }

    public function test_a_part_too_big_says_which_file_and_how_to_fix_it(): void
    {
        $run = new AiVerification;
        try {
            app(Verification::class)->receivePart($run, 2, 38, [
                ['path' => 'rmd-api/app/Chico.php', 'content' => str_repeat('a', 1_000)],
                ['path' => 'rmd-api/app/FotocheckRequestsController.php', 'content' => str_repeat('b', 107_998)],
            ]);
            $this->fail('debió rechazar la parte');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('La parte 2 pesa 109 KB y el máximo es 72 KB', $e->getMessage());
            $this->assertStringContainsString('«rmd-api/app/FotocheckRequestsController.php» (108 KB)', $e->getMessage());
            $this->assertStringContainsString('versión 1.3.0', $e->getMessage());
        }
    }

    public function test_a_cut_answer_keeps_its_complete_observations_instead_of_being_discarded(): void
    {
        // Como la parte 2 de Tecsur: dos observaciones completas y la tercera cortada a mitad (tope de salida).
        $cut = "```json\n{\"requirements\": [{\"key\": \"TEC-1\", \"status\": \"parcial\", \"evidence\": \"llave } dentro del texto\", \"file\": \"a.php\"}],\n"
            ."\"observations\": [\n{\"kind\": \"sospecha\", \"severity\": \"alta\", \"certainty\": \"media\", \"file\": \"rmd-api/app/Inscripciones.php\", \"line\": 274, \"evidence\": \"El valor \\\"2\\\" se convierte en 'INCOMPLETO'.\"},\n"
            ."{\"kind\": \"mejora\", \"severity\": \"media\", \"certainty\": \"alta\", \"file\": \"rmd-api/app/Inscripciones.php\", \"line\": 30, \"evidence\": \"Sin transacción.\"},\n"
            .'{"kind": "mejora", "severity": "media", "certainty": "alta", "requirement": "';
        [$json, $text, $incomplete] = Verification::readPart(['text' => $cut, 'truncated' => true]);
        $this->assertTrue($incomplete);
        $this->assertCount(2, $json['observations']);
        $this->assertSame(274, $json['observations'][0]['line']);
        $this->assertSame("El valor \"2\" se convierte en 'INCOMPLETO'.", $json['observations'][0]['evidence']);
        $this->assertCount(1, $json['requirements'], 'una llave dentro de un texto no confunde el rescate');
        $this->assertIsArray(json_decode($text, true));

        // Una respuesta completa pasa igual que antes; una vacía o sin nada completo no se inventa.
        $this->assertFalse(Verification::readPart(['text' => '{"requirements": [], "observations": []}'])[2]);
        $this->assertNull(Verification::readPart(['text' => '', 'truncated' => true])[0]);
        $this->assertNull(Verification::readPart(['text' => '```json\n{"requirements": [], "observations": [{"kind": "sos', 'truncated' => true])[0]);
    }

    public function test_the_ai_client_says_when_the_answer_hit_the_output_limit(): void
    {
        $provider = new AiProvider;
        $provider->forceFill(['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key_encrypted' => Crypt::encryptString('sk-ant-prueba'), 'enabled' => true]);
        Http::fake(['*' => Http::response(['content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => '{"observations": [']], 'stop_reason' => 'max_tokens', 'usage' => ['input_tokens' => 10, 'output_tokens' => 16000]])]);
        $result = app(AiClient::class)->complete($provider, 'sistema', 'código', Verification::PART_OUTPUT_TOKENS);
        $this->assertTrue($result['truncated']);
        Http::assertSent(fn ($request) => $request['max_tokens'] === 16000);
    }
}
