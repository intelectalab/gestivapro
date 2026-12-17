<?php

namespace Tests\Feature;

use App\Models\AiVerification;
use App\Support\Ai\Verification;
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
}
