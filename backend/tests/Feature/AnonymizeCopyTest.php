<?php

namespace Tests\Feature;

use App\Support\Ops\KeyRotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * S35 (S35-5): el anonimizador nunca toca la base de la aplicación y pide confirmar el nombre de la copia.
 * S26 (REL-02): toda columna cifrada está en la rotación de llaves (si no, se perdería al rotar la clave).
 */
class AnonymizeCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_encrypted_column_is_reencrypted_when_the_key_rotates(): void
    {
        $schema = trim(explode(',', (string) config('database.connections.pgsql.search_path', 'public'))[0], ' "');
        $columns = collect(DB::select("select table_name, column_name from information_schema.columns where table_schema = ? and column_name like '%\_encrypted' escape '\'", [$schema]))
            ->map(fn ($c) => $c->table_name.'.'.$c->column_name)->sort()->values()->all();
        $this->assertGreaterThanOrEqual(8, count($columns));
        $rotated = collect(KeyRotation::COLUMNS)->map(fn ($c) => $c[0].'.'.$c[1])->sort()->values()->all();
        $this->assertSame([], array_values(array_diff($columns, $rotated)), 'Columnas cifradas que la rotación de llaves no vuelve a cifrar.');
    }

    public function test_it_refuses_the_application_database_and_needs_confirmation(): void
    {
        $this->artisan('tfa:anonimizar-copia', ['conexion' => config('database.default')])->expectsOutputToContain('base de la aplicación')->assertExitCode(1);
        config(['database.connections.copia.database' => 'otra_base_de_copia']);
        $this->artisan('tfa:anonimizar-copia', ['conexion' => 'copia'])->expectsOutputToContain('--confirmar')->assertExitCode(1);
        $this->artisan('tfa:anonimizar-copia', ['conexion' => 'no_existe'])->assertExitCode(1);
    }
}
