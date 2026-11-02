<?php

namespace App\Support\Organizations;

use App\Models\IssueType;
use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Billing\Billing;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;

/** Crea una organización con sus datos de fábrica: roles (de organización y de proyecto), tipos de incidencia y apariencia. */
class ProvisionOrganization
{
    public function __construct(private readonly OrgContext $context) {}

    /**
     * @param  array{slug: string, name: string, kind?: string}  $data
     */
    public function handle(array $data): Organization
    {
        return DB::transaction(fn () => $this->context->runAsSystem(function () use ($data): Organization {
            $org = Organization::create($data + ['kind' => 'saas']);
            $this->syncFactoryData($org);
            OrgSetting::forceCreate(['org_id' => $org->id, 'key' => 'appearance', 'value' => []]);
            if ($org->isBilled()) {
                app(Billing::class)->startTrial($org); // S14-2: toda organización SaaS nace con su prueba de 14 días
            }

            return $org;
        }));
    }

    /**
     * Agrega lo de fábrica que le falte a la organización (al crearla o cuando una versión nueva
     * trae roles o tipos nuevos). No cambia lo que la organización ya ajustó.
     */
    public function syncFactoryData(Organization $org): void
    {
        $this->context->runAsSystem(function () use ($org): void {
            foreach (config('permissions.roles') as $scope => $roles) {
                $all = array_keys(config("permissions.permissions.$scope"));

                foreach ($roles as $key => [$name, $description, $permissions]) {
                    if (Role::where('org_id', $org->id)->where('key', $key)->exists()) {
                        continue;
                    }
                    $role = Role::forceCreate(['org_id' => $org->id, 'key' => $key, 'scope' => $scope, 'name' => $name, 'description' => $description, 'is_system' => true]);

                    foreach ($permissions === '*' ? $all : $permissions as $permission) {
                        RolePermission::forceCreate(['org_id' => $org->id, 'role_id' => $role->id, 'permission' => $permission]);
                    }
                }
            }

            $position = 0;
            foreach (config('projects.issue_types') as $key => [$name, $color]) {
                $position++;
                if (! IssueType::where('org_id', $org->id)->where('key', $key)->exists()) {
                    IssueType::forceCreate(['org_id' => $org->id, 'key' => $key, 'name' => $name, 'color' => $color, 'active' => true, 'position' => $position]);
                }
            }
        });
    }
}
