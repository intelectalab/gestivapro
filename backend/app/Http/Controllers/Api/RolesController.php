<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Configuración · Roles y permisos: roles de organización y de proyecto, con su matriz de permisos.
 * El rol Administrador siempre conserva todos los permisos, para que nadie quede fuera.
 */
class RolesController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        $catalog = config('permissions.permissions');
        $roles = Role::with('permissions')->orderBy('id')->get()->map(fn (Role $r) => [
            'id' => $r->id,
            'key' => $r->key,
            'scope' => $r->scope,
            'name' => $r->name,
            'description' => $r->description,
            'is_system' => $r->is_system,
            'locked' => $r->key === 'admin',
            'permissions' => $r->permissions->pluck('permission')->values(),
        ]);

        return response()->json(['data' => [
            'roles' => $roles,
            'catalog' => collect($catalog)->map(fn ($perms) => collect($perms)->map(fn ($p, $k) => ['key' => $k, 'name' => $p[0], 'description' => $p[1]])->values()),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(['org', 'project'])],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string'],
        ]);

        $role = DB::transaction(function () use ($data): Role {
            $role = Role::create(['key' => 'propio_'.Str::lower(Str::random(8)), 'scope' => $data['scope'], 'name' => $data['name'], 'description' => $data['description'] ?? null, 'is_system' => false]);
            $this->syncPermissions($role, $data['permissions'] ?? []);

            return $role;
        });

        $this->audit->record('role.create', "Creó el rol {$role->name}", $role, null, ['permisos' => $role->permissionKeys()]);

        return response()->json(['data' => ['id' => $role->id], 'message' => 'Rol creado.'], 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        if ($role->key === 'admin') {
            return response()->json(['message' => 'El rol Administrador siempre tiene todos los permisos.'], 422);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string'],
        ]);

        $before = ['nombre' => $role->name, 'permisos' => $role->permissionKeys()];
        DB::transaction(function () use ($role, $data): void {
            $role->update(array_intersect_key($data, array_flip(['name', 'description'])));
            if (array_key_exists('permissions', $data)) {
                $this->syncPermissions($role, $data['permissions']);
            }
        });
        $after = ['nombre' => $role->name, 'permisos' => $role->permissionKeys()];

        $this->audit->record('role.update', "Cambió el rol {$role->name}", $role, $before, $after);

        return response()->json(['message' => 'Rol guardado.']);
    }

    public function destroy(Role $role): JsonResponse
    {
        if ($role->is_system) {
            return response()->json(['message' => 'Los roles de fábrica no se eliminan.'], 422);
        }
        if (Membership::where('role_id', $role->id)->exists()) {
            return response()->json(['message' => 'Hay personas con este rol. Cámbiales el rol antes de eliminarlo.'], 422);
        }

        $role->delete();
        $this->audit->record('role.delete', "Eliminó el rol {$role->name}", $role);

        return response()->json(['message' => 'Rol eliminado.']);
    }

    /** Solo se guardan permisos del catálogo y del nivel del rol. */
    private function syncPermissions(Role $role, array $permissions): void
    {
        $valid = array_keys(config("permissions.permissions.{$role->scope}"));
        $permissions = array_values(array_unique(array_intersect($permissions, $valid)));

        RolePermission::where('role_id', $role->id)->delete();
        foreach ($permissions as $permission) {
            RolePermission::create(['role_id' => $role->id, 'permission' => $permission]);
        }
        $role->unsetRelation('permissions');
    }
}
