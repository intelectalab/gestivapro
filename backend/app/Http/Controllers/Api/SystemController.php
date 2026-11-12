<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Organizations\Appearance;
use Illuminate\Http\JsonResponse;

/** Datos públicos que la aplicación web necesita antes de ingresar. */
class SystemController extends Controller
{
    public function appearance(Appearance $appearance): JsonResponse
    {
        $data = $appearance->current();
        // Las etiquetas son un diccionario: vacío debe llegar como {} y no como [].
        $data['labels'] = (object) $data['labels'];

        return response()->json(['data' => $data]);
    }

    public function status(): JsonResponse
    {
        // S26 (REL-01): la versión no se muestra sin sesión (le diría a un atacante qué fallas buscar).
        return response()->json(['data' => ['ok' => true] + (auth('sanctum')->check() ? ['version' => config('app.version')] : [])]);
    }
}
