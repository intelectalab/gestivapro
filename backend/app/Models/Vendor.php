<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Proveedor de software (S12-2): la empresa evaluada en las auditorías. */
class Vendor extends Model
{
    use BelongsToOrg;

    protected $fillable = ['name', 'normalized', 'ruc', 'contact', 'notes'];

    public function audits(): HasMany
    {
        return $this->hasMany(Audit::class);
    }

    /** «DevSur S.A.C.» y «devsur sac» son el mismo proveedor. */
    public static function normalize(string $name): string
    {
        $s = Str::lower(Str::ascii(trim($name)));
        $s = preg_replace('/[^a-z0-9 ]+/', '', $s) ?? '';

        return trim(preg_replace('/\s+/', ' ', $s) ?? '');
    }

    /** El proveedor con ese nombre (lo crea si no existe). */
    public static function resolve(?string $name): ?self
    {
        $normalized = $name ? self::normalize($name) : '';
        if ($normalized === '') {
            return null;
        }

        return self::firstOrCreate(['normalized' => $normalized], ['name' => trim((string) $name)]);
    }
}
