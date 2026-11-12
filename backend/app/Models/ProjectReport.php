<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;

/** S31 (PEN-03, CAL-02): informe de preparación para pentest o de calidad por versión. PDF con huella y QR. */
class ProjectReport extends Model
{
    use BelongsToOrg;

    protected $fillable = ['project_id', 'version_id', 'kind', 'token', 'sha256', 'path', 'snapshot', 'issued_by', 'issued_by_name', 'issued_at', 'valid_until', 'status', 'published_at', 'published_by'];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'issued_at' => 'datetime', 'valid_until' => 'date', 'published_at' => 'datetime'];
    }

    public function publicState(): string
    {
        return match (true) {
            $this->status === 'reemplazado' => 'reemplazado',
            $this->valid_until->isPast() => 'vencido',
            default => 'vigente',
        };
    }
}
