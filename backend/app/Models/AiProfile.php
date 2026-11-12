<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrg;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** S34 (IAS-01, RN-200): perfil IA de un sitio o API del cliente. Sin perfil no se corren pruebas de IA. */
class AiProfile extends Model
{
    use BelongsToOrg;

    protected $fillable = ['asset_id', 'providers', 'rag', 'tools', 'memory', 'personal_data', 'environment', 'endpoint', 'canary', 'trap_phrases', 'server_checks', 'model_label', 'prompt_version', 'max_cases', 'updated_by'];

    protected $hidden = ['auth_header_encrypted'];

    protected function casts(): array
    {
        return ['providers' => 'array', 'rag' => 'array', 'tools' => 'array', 'endpoint' => 'array', 'trap_phrases' => 'array', 'server_checks' => 'array', 'max_cases' => 'integer'];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SecAsset::class, 'asset_id');
    }
}
