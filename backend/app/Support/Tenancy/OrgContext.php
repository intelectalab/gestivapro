<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Organización de la ejecución actual. Tres estados:
 *  - organización: las consultas quedan acotadas a esa organización;
 *  - sistema: sin acotar (consola, migraciones, plataforma);
 *  - ninguno: no se ve ningún dato de organización (negado por defecto).
 *
 * El estado se copia a la sesión de PostgreSQL para que la seguridad por filas (RLS)
 * aplique el mismo criterio que el filtro de Eloquent: si el código olvida filtrar,
 * la base igual se niega.
 */
class OrgContext
{
    private ?string $orgId = null;

    private bool $system = false;

    public function orgId(): ?string
    {
        return $this->orgId;
    }

    public function hasOrg(): bool
    {
        return $this->orgId !== null;
    }

    public function isSystem(): bool
    {
        return $this->system;
    }

    public function setOrg(string $orgId): void
    {
        $this->apply($orgId, false);
    }

    public function setSystem(): void
    {
        $this->apply(null, true);
    }

    public function clear(): void
    {
        $this->apply(null, false);
    }

    public function runAsSystem(callable $callback): mixed
    {
        return $this->runWith(null, true, $callback);
    }

    public function runForOrg(string $orgId, callable $callback): mixed
    {
        return $this->runWith($orgId, false, $callback);
    }

    private function runWith(?string $orgId, bool $system, callable $callback): mixed
    {
        [$prevOrg, $prevSystem] = [$this->orgId, $this->system];
        $this->apply($orgId, $system);

        try {
            return $callback();
        } finally {
            $this->apply($prevOrg, $prevSystem);
        }
    }

    private function apply(?string $orgId, bool $system): void
    {
        $this->orgId = $orgId;
        $this->system = $system;

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::select('select set_config(?, ?, false), set_config(?, ?, false)', [
            'app.org_id', $orgId ?? '',
            'app.bypass_rls', $system ? 'on' : 'off',
        ]);
    }
}
