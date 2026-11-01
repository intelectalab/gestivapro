<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Error de la aplicación agrupado por clase, archivo y línea (de la plataforma, sin organización). */
class ErrorEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['first_at' => 'datetime', 'last_at' => 'datetime', 'count' => 'integer', 'line' => 'integer'];
    }
}
