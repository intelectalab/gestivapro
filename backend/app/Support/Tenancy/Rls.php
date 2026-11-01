<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Seguridad por filas (Row Level Security) por organización: segunda barrera,
 * debajo del filtro de Eloquent. Se llama desde la migración de cada tabla con org_id.
 */
class Rls
{
    public static function enable(string $table): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        // FORCE: la regla también aplica al dueño de la tabla (el usuario de la aplicación).
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement(<<<SQL
            CREATE POLICY org_isolation ON {$table}
            USING (
                current_setting('app.bypass_rls', true) = 'on'
                OR org_id = NULLIF(current_setting('app.org_id', true), '')::uuid
            )
            WITH CHECK (
                current_setting('app.bypass_rls', true) = 'on'
                OR org_id = NULLIF(current_setting('app.org_id', true), '')::uuid
            )
        SQL);
    }

    /**
     * Catálogo compartido (S11): las filas con org_id nulo son de fábrica y las leen todas las
     * organizaciones; cada organización solo escribe las suyas.
     */
    public static function enableShared(string $table): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement(<<<SQL
            CREATE POLICY org_isolation ON {$table}
            USING (
                current_setting('app.bypass_rls', true) = 'on'
                OR org_id IS NULL
                OR org_id = NULLIF(current_setting('app.org_id', true), '')::uuid
            )
            WITH CHECK (
                current_setting('app.bypass_rls', true) = 'on'
                OR org_id = NULLIF(current_setting('app.org_id', true), '')::uuid
            )
        SQL);
    }
}
