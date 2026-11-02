<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\NoticeMail;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Mail\PlatformMail;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Plataforma › Correo (solo superadministrador, decisiones C-1 a C-6 del 02/11/2026): el correo general que usan
 * los correos del sistema y las organizaciones que no ponen el suyo. Mismo formato que Cobros y facturación:
 * guardar o desconectar pide el segundo factor, la clave se guarda cifrada y nunca vuelve al navegador, y la
 * bitácora registra el cambio sin la clave. Solo se guarda lo que acaba de enviar un correo de prueba (C-3).
 */
class PlatformMailController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => PlatformMail::public() + ['elastic' => PlatformMail::ELASTIC]]);
    }

    /** Correo de prueba al superadministrador con los datos del formulario (sin guardarlos). */
    public function test(Request $request): JsonResponse
    {
        $settings = PlatformMail::merge($this->validated($request));
        if ($problem = $this->sendTest($request, $settings)) {
            return $problem;
        }

        return response()->json(['message' => 'Enviamos un correo de prueba a '.$request->user()->email.'. Si llegó, ya puedes guardar.']);
    }

    /** Probar y guardar: primero envía la prueba con estos mismos datos; si falla, no se guarda nada. */
    public function update(Request $request, MfaService $mfa): JsonResponse
    {
        $data = $this->validated($request);
        if ($problem = $this->checkMfa($request, $mfa, 'cambiar el correo de la plataforma')) {
            return $problem;
        }
        $settings = PlatformMail::merge($data);
        if (blank($settings['password'])) {
            return response()->json(['message' => 'Falta la clave del servidor de correo.', 'errors' => ['password' => ['Pega la clave del usuario SMTP.']]], 422);
        }
        if ($problem = $this->sendTest($request, $settings)) {
            return $problem;
        }
        $wasConfigured = PlatformMail::configured();
        PlatformMail::save($data, $request->user()->id);
        PlatformMail::recordSent();
        $this->audit->record('platform.mail', ($wasConfigured ? 'Cambió' : 'Configuró').' el correo de la plataforma'.(filled($data['password'] ?? null) ? ' (clave nueva)' : ''), null, null, ['servidor' => $settings['host'], 'puerto' => $settings['port'], 'remitente' => $settings['from_address']]);

        return response()->json(['message' => 'Correo de la plataforma guardado: los correos salen desde '.$settings['from_address'].'.']);
    }

    public function destroy(Request $request, MfaService $mfa): JsonResponse
    {
        if ($problem = $this->checkMfa($request, $mfa, 'quitar el correo de la plataforma')) {
            return $problem;
        }
        PlatformMail::forget();
        $this->audit->record('platform.mail', 'Quitó el correo de la plataforma (vuelve el del archivo .env)');

        return response()->json(['message' => 'Correo quitado. Se usa el del archivo .env del servidor.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'port' => ['required', 'integer', Rule::in([25, 465, 587, 2525])],
            'encryption' => ['required', Rule::in(['tls', 'ssl', 'none'])],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['required', 'email', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:120'],
        ], [
            'port.in' => 'El puerto debe ser 25, 465, 587 o 2525.',
            'host.regex' => 'El servidor solo puede tener letras, números, puntos y guiones.',
            'from_address.required' => 'Escribe la dirección desde la que salen los correos.',
        ]);
    }

    /** @param  array<string, mixed>  $settings */
    private function sendTest(Request $request, array $settings): ?JsonResponse
    {
        try {
            $this->mailerFor($settings)->to($request->user()->email)->send(new NoticeMail(
                'Correo de prueba de la plataforma',
                'El correo de la plataforma funciona',
                ['Este correo se envió desde Plataforma › Correo con los datos que escribiste.'],
            ));
        } catch (Throwable $e) {
            report($e);
            PlatformMail::recordError($e->getMessage());

            return response()->json(['message' => 'No se pudo enviar el correo de prueba. Revisa el servidor, el puerto, el cifrado, el usuario y la clave; no se guardó nada.'], 422);
        }

        return null;
    }

    /** @param  array<string, mixed>  $settings */
    private function mailerFor(array $settings): Mailer
    {
        // En pruebas automáticas no sale ningún correo real.
        if (app()->environment('testing')) {
            return Mail::mailer();
        }

        return tap(Mail::build(PlatformMail::transport($settings)), fn (Mailer $mailer) => $mailer->alwaysFrom($settings['from_address'], $settings['from_name'] ?: config('app.name')));
    }

    private function checkMfa(Request $request, MfaService $mfa, string $what): ?JsonResponse
    {
        $code = (string) $request->input('code', '');
        if ($code === '') {
            return response()->json(['message' => 'Escribe el código de tu app autenticadora.', 'errors' => ['code' => ['Escribe el código de tu app autenticadora.']]], 422);
        }
        if (! $mfa->verifyLogin($request->user(), $code)) {
            $this->audit->record('platform.mail_mfa_failed', "Código de segundo factor incorrecto al {$what}");

            return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }

        return null;
    }
}
