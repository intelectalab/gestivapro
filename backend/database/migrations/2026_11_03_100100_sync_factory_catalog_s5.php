<?php

use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\Migrations\Migration;

/**
 * Datos de fábrica nuevos de S5 para lo que ya existía: el Área de revisión acepta riesgos y fuerza
 * entregas en todos los proyectos que ve (S5-4, S5-9), y el Administrador recibe los dos permisos nuevos.
 */
return new class extends Migration
{
    private const NEW_PERMISSIONS = ['risk_accept_all', 'delivery_force_all'];

    public function up(): void
    {
        app(OrgContext::class)->runAsSystem(function (): void {
            foreach (config('permissions.roles.org') as $key => [, , $permissions]) {
                $add = $permissions === '*' ? self::NEW_PERMISSIONS : array_intersect(self::NEW_PERMISSIONS, $permissions);
                foreach (Role::where('scope', 'org')->where('key', $key)->where('is_system', true)->get() as $role) {
                    foreach ($add as $permission) {
                        $row = RolePermission::firstOrNew(['role_id' => $role->id, 'permission' => $permission]);
                        $row->org_id = $role->org_id;
                        $row->save();
                    }
                }
            }
        });
    }

    public function down(): void
    {
        // Nada que deshacer.
    }
};
