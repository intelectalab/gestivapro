<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Organización: la interna (GSC), un cliente SaaS o una instalación dedicada. */
class Organization extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    public const KINDS = ['interna', 'saas', 'dedicada'];

    protected $fillable = ['slug', 'name', 'kind', 'status', 'ruc', 'billing_name', 'billing_address', 'custom_domain', 'trial_ends_on'];

    protected function casts(): array
    {
        return ['trial_ends_on' => 'date'];
    }

    public function isActive(): bool
    {
        return $this->status === 'activa';
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'org_id');
    }
}
