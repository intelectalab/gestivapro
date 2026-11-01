<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

class RolePermission extends Model
{
    use BelongsToOrg;

    public $timestamps = false;

    protected $fillable = ['role_id', 'permission'];
}
