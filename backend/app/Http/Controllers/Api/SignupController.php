<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LegalDocument;
use App\Support\Auth\PasswordPolicy;
use App\Support\Billing\Billing;
use App\Support\Billing\MercadoPago;
use App\Support\Billing\Signups;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Sin sesión: registro de una empresa (S14-1) y avisos de Mercado Pago (S14-4).
 * Contra robots, lo mismo que los formularios públicos (S7a-3): campo trampa, sello con hora firmado,
 * tiempo mínimo y límite de pedidos por IP. Sin CAPTCHA de terceros.
 */
class SignupController extends Controller
{
    private const TRAP = 'sitio_web';

    private const MIN_SECONDS = 4;

    private const MAX_AGE = 3600;

    public function show(): JsonResponse
    {
        if (! Signups::enabled()) {
            return response()->json(['data' => ['enabled' => false]]);
        }
        $t = (string) now()->timestamp;

        return response()->json(['data' => [
            'enabled' => true,
            'trial_days' => (int) config('billing.trial_days'),
            'legal' => collect(LegalDocument::current())->map(fn (LegalDocument $d, string $kind) => ['kind' => $kind, 'name' => LegalDocument::KINDS[$kind], 'version' => $d->version, 'body' => $d->body])->values(),
            'stamp' => $t.'.'.hash_hmac('sha256', 'registro|'.$t, (string) config('app.signing_key')),
            'trap' => self::TRAP,
        ]]);
    }

    public function store(Request $request, Signups $signups): JsonResponse
    {
        if (! Signups::enabled()) {
            return response()->json(['message' => 'El registro todavía no está abierto.'], 404);
        }
        $this->checkSpam($request);
        $versions = Signups::currentVersions();
        $validator = Validator::make($request->all(), [
            'business_name' => ['required', 'string', 'min:2', 'max:150'],
            'ruc' => ['required', 'string', 'regex:/^\d{11}$/'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:200'],
            'accepted' => ['required', 'array'],
        ], [
            'ruc.regex' => 'El RUC tiene 11 dígitos.',
            'accepted.required' => 'Acepta los términos, la política de privacidad y el acuerdo de tratamiento de datos.',
        ]);
        $validator->after(function ($v) use ($request, $versions): void {
            $ruc = (string) $request->input('ruc');
            if (preg_match('/^\d{11}$/', $ruc) && ! Signups::validRuc($ruc)) {
                $v->errors()->add('ruc', 'Ese RUC no es válido: revisa los números.');
            } elseif (preg_match('/^\d{11}$/', $ruc) && Signups::rucTaken($ruc)) {
                $v->errors()->add('ruc', 'Ese RUC ya tiene una cuenta. Pide a su administrador que te invite.');
            }
            foreach ($versions as $kind => $version) {
                if (($request->input("accepted.{$kind}")) !== $version) {
                    $v->errors()->add('accepted', 'Acepta los términos, la política de privacidad y el acuerdo de tratamiento de datos.');
                    break;
                }
            }
            PasswordPolicy::validate($v, 'password', (string) $request->input('password'), 12, null, (string) $request->input('email'), (string) $request->input('name'));
        });
        $data = $validator->validate();
        $signups->register($data, array_intersect_key($data['accepted'], $versions), $request->ip());

        return response()->json(['message' => "Te enviamos un enlace a {$data['email']} para confirmar la cuenta. Vale ".Signups::HOURS.' horas.'], 201);
    }

    public function confirm(Request $request, Signups $signups): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:48']]);
        $org = $signups->confirm($data['token']);

        return response()->json(['message' => 'Cuenta confirmada. Tu prueba gratuita termina el '.$org->trial_ends_on->format('d/m/Y').'; te avisaremos '.config('billing.trial_warn_days').' días antes. Ya puedes ingresar.']);
    }

    /**
     * Aviso de Mercado Pago. Solo se acepta con firma válida (si hay clave configurada) y nunca se cree lo
     * que trae: se vuelve a leer el pago en Mercado Pago. Responde rápido para que no reintente de más.
     */
    public function mercadoPago(Request $request, Billing $billing, MercadoPago $mp, OrgContext $context): JsonResponse
    {
        $id = (string) ($request->query('data_id') ?? $request->input('data.id') ?? $request->query('id') ?? '');
        $type = (string) ($request->input('type') ?? $request->query('type') ?? $request->query('topic') ?? '');
        if ($id === '' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            return response()->json(['message' => 'Aviso sin datos.'], 200);
        }
        if (! $mp->validSignature($request, $id)) {
            Log::warning('Aviso de Mercado Pago con firma no válida', ['tipo' => $type]);

            return response()->json(['message' => 'Firma no válida.'], 403);
        }
        try {
            $context->runAsSystem(fn () => $billing->handleNotification($type, $id));
        } catch (RuntimeException $e) {
            // Mercado Pago reintenta los avisos que no responden 200/201.
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['message' => 'Recibido.']);
    }

    private function checkSpam(Request $request): void
    {
        if (filled($request->input(self::TRAP))) {
            throw ValidationException::withMessages(['form' => 'No se pudo enviar.']);
        }
        [$t, $sig] = array_pad(explode('.', (string) $request->input('stamp'), 2), 2, '');
        $valid = ctype_digit($t) && hash_equals(hash_hmac('sha256', 'registro|'.$t, (string) config('app.signing_key')), $sig);
        $age = now()->timestamp - (int) $t;
        if (! $valid || $age > self::MAX_AGE) {
            throw ValidationException::withMessages(['form' => 'El formulario venció. Recarga la página y vuelve a enviarlo.']);
        }
        if ($age < self::MIN_SECONDS) {
            throw ValidationException::withMessages(['form' => 'Espera unos segundos y vuelve a enviarlo.']);
        }
    }
}
