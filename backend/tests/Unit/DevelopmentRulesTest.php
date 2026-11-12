<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * S35 (QA-03) · Reglas permanentes del desarrollo de GestivaPro:
 *  - S35-4: las migraciones solo agregan. En up() no se borra ni se renombra nada (eso va en la versión siguiente, después
 *    de dejar de usarlo); así se puede volver a la versión anterior sin restaurar la base. Rige desde S26.
 *  - RN-155: una prueba inestable se marca con #[Group('inestable')] y la línea «inestable: <incidencia> hasta AAAA-MM-DD»;
 *    como máximo 5 a la vez y 14 días de cuarentena. La CI las corre aparte y publica la lista.
 */
class DevelopmentRulesTest extends TestCase
{
    /** Primera migración a la que se aplica la regla (S26). */
    private const SINCE = '2026_11_15_000000';

    public function test_migrations_only_add_since_s26(): void
    {
        $problems = [];
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
            if (strcmp(basename($file), self::SINCE) < 0) {
                continue;
            }
            $code = (string) file_get_contents($file);
            $up = preg_match('/function\s+up\s*\(\)[^{]*\{(.*?)\n    \}/s', $code, $m) ? $m[1] : $code;
            foreach (['dropColumn', 'dropIfExists', 'renameColumn', 'dropTable', 'rename(', '->change()', 'DROP TABLE', 'DROP COLUMN', 'RENAME COLUMN'] as $bad) {
                if (stripos($up, $bad) !== false) {
                    $problems[] = basename($file)." usa «{$bad}» en up()";
                }
            }
        }
        $this->assertSame([], $problems, "Las migraciones solo agregan (S35-4):\n".implode("\n", $problems));
    }

    public function test_quarantined_tests_have_an_issue_and_at_most_14_days(): void
    {
        $quarantined = [];
        $problems = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__)));
        foreach ($it as $file) {
            if (! str_ends_with((string) $file, 'Test.php') || str_ends_with((string) $file, 'DevelopmentRulesTest.php')) {
                continue;
            }
            $code = (string) file_get_contents((string) $file);
            if (! preg_match_all("/#\[Group\('inestable'\)\]/", $code, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[0] as [, $offset]) {
                $around = substr($code, max(0, $offset - 400), 800);
                $name = basename((string) $file);
                $quarantined[] = $name;
                if (! preg_match('/inestable:\s*(\S+)\s+hasta\s+(\d{4}-\d{2}-\d{2})/u', $around, $q)) {
                    $problems[] = "{$name}: falta «inestable: <incidencia> hasta AAAA-MM-DD»";

                    continue;
                }
                $until = strtotime($q[2]);
                if ($until < strtotime('today')) {
                    $problems[] = "{$name}: la cuarentena venció el {$q[2]} (arreglarla o quitarla)";
                } elseif ($until > strtotime('+14 days')) {
                    $problems[] = "{$name}: la cuarentena pasa de 14 días ({$q[2]})";
                }
            }
        }
        $this->assertLessThanOrEqual(5, count($quarantined), 'Como máximo 5 pruebas en cuarentena: '.implode(', ', $quarantined));
        $this->assertSame([], $problems, implode("\n", $problems));
    }
}
