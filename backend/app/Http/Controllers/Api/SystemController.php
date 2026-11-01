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
        return response()->json(['data' => ['ok' => true, 'version' => config('app.version')]]);
    }
}
