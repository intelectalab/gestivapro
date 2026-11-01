<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** Reporte programado: se envía por correo a quien lo programó (semanal o mensual). */
class ReportSchedule extends Model
{
    use BelongsToOrg;

    protected $fillable = ['user_id', 'report', 'filters', 'frequency', 'last_sent_at', 'last_error'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'last_sent_at' => 'datetime'];
    }
}
