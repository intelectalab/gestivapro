<?php

use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Projects\ProjectFactory;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\Migrations\Migration;

/**
 * Datos de fábrica nuevos de S3 para lo que ya existía: el tipo «Requisito», los permisos nuevos
 * (ver código, registrar despliegues, desplegar a Producción) en los roles de fábrica, y los entornos
 * y fases del ciclo de vida de cada proyecto.
 */
return new class extends Migration
{
    private const NEW_PERMISSIONS = ['code_view', 'deploy', 'deploy_prod'];

    public function up(): void
    {
        $provision = app(ProvisionOrganization::class);
        foreach (Organization::all() as $org) {
            $provision->syncFactoryData($org);
        }

        app(OrgContext::class)->runAsSystem(function (): void {
            foreach (config('permissions.roles.project') as $key => [, , $permissions]) {
                $add = array_intersect(self::NEW_PERMISSIONS, $permissions);
                foreach (Role::where('scope', 'project')->where('key', $key)->where('is_system', true)->get() as $role) {
                    foreach ($add as $permission) {
                        RolePermission::firstOrCreate(['org_id' => $role->org_id, 'role_id' => $role->id, 'permission' => $permission]);
                    }
                }
            }

            $factory = app(ProjectFactory::class);
            foreach (Project::withTrashed()->get() as $project) {
                $factory->setUpDelivery($project);
            }
        });
    }

    public function down(): void
    {
        // Nada que deshacer: lo nuevo se borra con sus tablas.
    }
};
