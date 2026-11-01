<?php

namespace App\Support\Organizations;

use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;

/** Crea una organización con sus roles de fábrica (de organización y de proyecto) y su apariencia. */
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

            foreach (config('permissions.roles') as $scope => $roles) {
                $all = array_keys(config("permissions.permissions.$scope"));

                foreach ($roles as $key => [$name, $description, $permissions]) {
                    $role = Role::forceCreate(['org_id' => $org->id, 'key' => $key, 'scope' => $scope, 'name' => $name, 'description' => $description, 'is_system' => true]);

                    foreach ($permissions === '*' ? $all : $permissions as $permission) {
                        RolePermission::forceCreate(['org_id' => $org->id, 'role_id' => $role->id, 'permission' => $permission]);
                    }
                }
            }

            OrgSetting::forceCreate(['org_id' => $org->id, 'key' => 'appearance', 'value' => []]);

            return $org;
        }));
    }
}
