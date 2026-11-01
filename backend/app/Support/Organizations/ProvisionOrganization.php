<?php

namespace App\Support\Organizations;

use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;

/** Crea una organización con sus roles de fábrica y su apariencia por defecto. */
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
            $all = array_keys(config('permissions.permissions'));

            foreach (config('permissions.roles') as $key => [$name, $description, $permissions]) {
                $role = Role::forceCreate(['key' => $key, 'name' => $name, 'description' => $description, 'is_system' => true, 'org_id' => $org->id]);

                foreach ($permissions === '*' ? $all : $permissions as $permission) {
                    RolePermission::forceCreate(['org_id' => $org->id, 'role_id' => $role->id, 'permission' => $permission]);
                }
            }

            OrgSetting::forceCreate(['org_id' => $org->id, 'key' => 'appearance', 'value' => ['display_name' => $org->name]]);

            return $org;
        }));
    }
}
