<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** EPSS y KEV de un CVE. Datos públicos, iguales para todas las organizaciones. */
class VulnIntel extends Model
{
    protected $table = 'vuln_intel';

    protected $primaryKey = 'cve';

    public $incrementing = false;

    protected $keyType = 'string';

    public const CREATED_AT = null;

    protected $fillable = ['cve', 'epss', 'percentile', 'epss_date', 'kev', 'kev_date'];

    protected function casts(): array
    {
        return ['epss' => 'float', 'percentile' => 'float', 'epss_date' => 'date', 'kev' => 'boolean', 'kev_date' => 'date'];
    }
}
