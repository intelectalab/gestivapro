<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Texto legal versionado (términos, privacidad, acuerdo de tratamiento Ley 29733). Se acepta una versión concreta. */
class LegalDocument extends Model
{
    public const KINDS = ['terminos' => 'Términos y condiciones', 'privacidad' => 'Política de privacidad', 'tratamiento' => 'Acuerdo de tratamiento de datos (Ley 29733)'];

    protected $fillable = ['kind', 'version', 'body', 'created_by'];

    /** @return array<string, self> la versión vigente de cada texto */
    public static function current(): array
    {
        $out = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $doc = self::where('kind', $kind)->orderByDesc('id')->first();
            if ($doc) {
                $out[$kind] = $doc;
            }
        }

        return $out;
    }
}
