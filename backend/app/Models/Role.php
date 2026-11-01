<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Rol dentro de una organización (los de fábrica tienen is_system). */
class Role extends Model
{
    use BelongsToOrg;

    protected $fillable = ['key', 'scope', 'name', 'description', 'is_system'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(RolePermission::class);
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        return $this->permissions()->pluck('permission')->all();
    }
}
