<?php

namespace App\Support\Ops;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Mensajes de error de la API en español y diciendo qué hacer. Los mensajes propios del sistema
 * («No encontramos ese proyecto», «El proyecto está archivado»…) se respetan; solo se reemplazan los
 * que Laravel escribe por su cuenta en inglés. Una falla del servidor lleva un código corto (E-XXXXXX)
 * que es el mismo que se ve en Plataforma › Copias y salud › Errores recientes.
 */
class ApiErrors
{
    public const MESSAGES = [
        401 => 'Tu sesión terminó. Vuelve a ingresar.',
        403 => 'No tienes permiso para hacer esto. Pídelo al administrador de tu organización.',
        404 => 'Esa dirección no existe en el sistema.',
        405 => 'Esa acción no está disponible en esta dirección.',
        413 => 'El archivo es demasiado grande para subirlo. Revisa el tamaño máximo indicado junto al campo.',
        419 => 'La página estuvo abierta mucho tiempo. Recárgala e intenta de nuevo.',
        503 => 'El sistema se está actualizando. Vuelve a intentar en un minuto.',
    ];

    /** Textos que Laravel y Symfony escriben solos (en inglés): se cambian por los de arriba. */
    private const ENGLISH = ['', 'Unauthenticated.', 'This action is unauthorized.', 'CSRF token mismatch.', 'Service Unavailable', 'Not Found', 'Forbidden', 'Unauthorized'];

    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        // Las que ya traen su respuesta (límite del plan, validación…) siguen su camino.
        if (! ($request->is('api/*') || $request->expectsJson()) || $e instanceof ValidationException || $e instanceof HttpResponseException) {
            return null;
        }

        if ($e instanceof AuthenticationException) {
            return response()->json(['message' => self::MESSAGES[401]], 401);
        }
        if ($e instanceof AuthorizationException) {
            return response()->json(['message' => self::isEnglish($e->getMessage()) ? self::MESSAGES[403] : $e->getMessage()], 403);
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $message = $e->getMessage();
            if (! self::isEnglish($message) || ! isset(self::MESSAGES[$status])) {
                return null;
            }

            return response()->json(['message' => self::MESSAGES[$status]], $status, $e->getHeaders());
        }

        // En local se ve el detalle del error para corregirlo; en producción, el mensaje con su código.
        if (config('app.debug')) {
            return null;
        }
        $reference = ErrorLog::reference($e);

        return response()->json([
            'message' => "Algo falló en el servidor y ya quedó registrado. Intenta de nuevo en unos minutos. Si sigue, avisa a soporte con el código {$reference}.",
            'code' => 'server_error',
            'reference' => $reference,
        ], 500);
    }

    private static function isEnglish(string $message): bool
    {
        return in_array($message, self::ENGLISH, true)
            || str_starts_with($message, 'The route ')
            || str_contains($message, 'method is not supported');
    }
}
