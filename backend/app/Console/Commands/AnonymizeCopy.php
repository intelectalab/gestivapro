<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * S35 (QA-03, S35-5, RN-156): una copia real de Producción solo se usa para probar una migración riesgosa, y antes se
 * anonimiza en el mismo servidor. Este comando anonimiza (o solo verifica, con --verificar) una COPIA restaurada en otra
 * base, a la que se llega con la conexión indicada. Nunca toca la base de la aplicación: si la conexión apunta a la
 * misma base, se niega. El resultado de la verificación es la evidencia que se guarda con la versión.
 *
 * Qué cambia: correos (persona<id>@ejemplo.invalid), nombres de personas, contraseñas, toda columna «*_encrypted»
 * (claves, tokens, segundos factores, credenciales de prueba), huellas de tokens, IP, navegador, RUC, teléfonos y datos
 * de facturación. Se corre con el dueño de la copia (DB_COPY_USERNAME): apaga un momento los disparadores propios de cada
 * tabla, como el que impide modificar la bitácora.
 */
class AnonymizeCopy extends Command
{
    protected $signature = 'tfa:anonimizar-copia {conexion : Conexión de config/database.php que apunta a la COPIA} {--confirmar= : Nombre de la base de la copia, para confirmar} {--verificar : Solo verifica, sin cambiar nada} {--json= : Guarda la evidencia en este archivo}';

    protected $description = 'Anonimiza (o verifica) una copia de la base de datos antes de usarla para probar';

    public function handle(): int
    {
        $name = (string) $this->argument('conexion');
        $config = config("database.connections.{$name}");
        $app = config('database.connections.'.config('database.default'));
        if (! is_array($config) || ($config['driver'] ?? '') !== 'pgsql') {
            $this->error('La conexión no existe o no es PostgreSQL.');

            return self::FAILURE;
        }
        if (($config['database'] ?? null) === ($app['database'] ?? null) && ($config['host'] ?? null) === ($app['host'] ?? null) && (string) ($config['port'] ?? '') === (string) ($app['port'] ?? '')) {
            $this->error('Esa conexión apunta a la base de la aplicación: solo se anonimiza una copia restaurada en otra base.');

            return self::FAILURE;
        }
        if (! $this->option('verificar') && $this->option('confirmar') !== ($config['database'] ?? null)) {
            $this->error('Para anonimizar escribe el nombre de la base de la copia en --confirmar.');

            return self::FAILURE;
        }
        $db = DB::connection($name);
        $db->statement("select set_config('app.bypass_rls', 'on', false)");
        $schema = trim(explode(',', (string) ($config['search_path'] ?? 'public'))[0], ' "');
        $columns = collect($db->select('select c.table_name, c.column_name, c.is_nullable from information_schema.columns c join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = \'BASE TABLE\' where c.table_schema = ?', [$schema]))->groupBy('table_name');

        if (! $this->option('verificar')) {
            $db->transaction(fn () => $this->anonymize($db, $columns));
            $this->info('Copia anonimizada.');
        }
        $evidence = $this->verify($db, $columns);
        $this->table(['Comprobación', 'Pendientes'], collect($evidence['checks'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        if ($file = $this->option('json')) {
            file_put_contents($file, json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $this->line($evidence['ok'] ? 'Verificación correcta: la copia no tiene datos personales ni secretos.' : 'La copia todavía tiene datos personales o secretos.');

        return $evidence['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /** @param  Collection<string, Collection<int, object>>  $columns */
    private function anonymize(Connection $db, $columns): void
    {
        $password = Hash::make(Str::random(40));
        foreach ($columns as $table => $cols) {
            $names = $cols->pluck('column_name')->all();
            $hasId = in_array('id', $names, true);
            $set = [];
            foreach ($cols as $c) {
                $col = $c->column_name;
                $nullable = $c->is_nullable === 'YES';
                $q = self::q($col);
                $set[$col] = match (true) {
                    str_ends_with($col, '_encrypted') || $col === 'token_hash' || $col === 'remember_token' => $nullable ? 'null' : 'md5(random()::text)',
                    $col === 'email' || str_ends_with($col, '_email') => $hasId ? "'persona' || id || '@ejemplo.invalid'" : "'persona@ejemplo.invalid'",
                    $col === 'password' => $db->getPdo()->quote($password),
                    $col === 'ip' || str_ends_with($col, '_ip') || $col === 'ip_address' || $col === 'user_agent' => $nullable ? 'null' : "''",
                    $table === 'sessions' && $col === 'payload' => "''",
                    $table === 'audit_logs' && $col === 'summary' => "'Acción registrada (texto anonimizado)'",
                    $table === 'audit_logs' && in_array($col, ['before', 'after'], true) => 'null',
                    $col === 'ruc' => "'20000000000'",
                    in_array($col, ['phone', 'telefono', 'celular', 'contact_phone'], true) => $nullable ? 'null' : "''",
                    in_array($col, ['billing_name', 'billing_address', 'contact_name'], true) => $nullable ? 'null' : "'Dato de prueba'",
                    $table === 'users' && $col === 'name' => "'Persona ' || id",
                    $col === 'github_login' => $nullable ? 'null' : "''",
                    default => null,
                };
                if ($set[$col] === null) {
                    unset($set[$col]);
                } else {
                    $set[$col] = "{$q} = ".$set[$col];
                }
            }
            if ($set !== []) {
                // En la copia se apagan un momento los disparadores propios (por ejemplo, la bitácora que no se
                // modifica): por eso este comando se corre con el dueño de la copia, nunca contra la base real.
                $db->statement('alter table "'.$table.'" disable trigger user');
                $db->statement('update "'.$table.'" set '.implode(', ', $set));
                $db->statement('alter table "'.$table.'" enable trigger user');
            }
        }
    }

    /**
     * @param  Collection<string, Collection<int, object>>  $columns
     * @return array{ok: bool, at: string, database: string, checks: array<string, int>}
     */
    private function verify(Connection $db, $columns): array
    {
        $checks = ['correos reales' => 0, 'secretos sin borrar' => 0, 'direcciones IP' => 0, 'teléfonos o DNI en personas' => 0];
        foreach ($columns as $table => $cols) {
            foreach ($cols as $c) {
                $col = self::q($c->column_name);
                $t = self::q($table);
                if ($c->column_name === 'email' || str_ends_with($c->column_name, '_email')) {
                    $checks['correos reales'] += (int) $db->scalar("select count(*) from {$t} where {$col} is not null and {$col} not like '%@ejemplo.invalid'");
                } elseif (str_ends_with($c->column_name, '_encrypted')) {
                    $checks['secretos sin borrar'] += (int) $db->scalar("select count(*) from {$t} where {$col} is not null and length({$col}) > 32");
                } elseif ($c->column_name === 'ip' || $c->column_name === 'ip_address' || str_ends_with($c->column_name, '_ip')) {
                    $checks['direcciones IP'] += (int) $db->scalar("select count(*) from {$t} where {$col} is not null and {$col} <> ''");
                }
            }
        }
        if ($columns->has('users')) {
            $checks['teléfonos o DNI en personas'] = (int) $db->scalar("select count(*) from users where name ~ '[0-9]{8}'");
        }

        return ['ok' => array_sum($checks) === 0, 'at' => now()->toIso8601String(), 'database' => (string) $db->getDatabaseName(), 'checks' => $checks];
    }
}
