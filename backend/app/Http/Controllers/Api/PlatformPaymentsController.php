<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Billing\BillingConfig;
use App\Support\Billing\MercadoPago;
use App\Support\Billing\Mifact;
use App\Support\Billing\Signups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Plataforma › Negocio y planes › Cobros y facturación (solo superadministrador, decisiones del 01/11/2026):
 * la cuenta de Mercado Pago de la plataforma y la facturación electrónica con Mifact (apagada de fábrica).
 * Guardar o desconectar pide el código del segundo factor; las claves se guardan cifradas, nunca vuelven al
 * navegador y la bitácora registra el cambio sin sus valores.
 */
class PlatformPaymentsController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'mercadopago' => BillingConfig::public(BillingConfig::MP),
            'mifact' => BillingConfig::public(BillingConfig::MIFACT),
            'payments_on' => BillingConfig::paymentsOn(),
            'invoicing_on' => BillingConfig::invoicingOn(),
            'webhook_url' => rtrim((string) config('app.url'), '/').'/api/pagos/mercadopago/aviso',
        ]]);
    }

    /** Conectar o cambiar la cuenta: una clave nueva se comprueba con Mercado Pago antes de guardarla. */
    public function updateMercadoPago(Request $request, MercadoPago $mp, MfaService $mfa): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'access_token' => ['nullable', 'string', 'max:300', 'regex:/^(TEST|APP_USR)-[A-Za-z0-9_-]+$/'],
            'public_key' => ['nullable', 'string', 'max:300', 'regex:/^(TEST|APP_USR)-[A-Za-z0-9_-]+$/'],
            'webhook_secret' => ['nullable', 'string', 'max:300'],
            'transfer_instructions' => ['nullable', 'string', 'max:1000'],
        ], [
            'access_token.regex' => 'El Access Token empieza con TEST- (prueba) o APP_USR- (producción).',
            'public_key.regex' => 'La clave pública empieza con TEST- o APP_USR-.',
        ]);
        if ($problem = $this->checkMfa($request, $mfa, 'cambiar la cuenta de Mercado Pago')) {
            return $problem;
        }
        $current = BillingConfig::mercadoPago();
        $values = $data;
        if (filled($data['access_token'] ?? null)) {
            try {
                $values['account'] = $mp->describeAccount($data['access_token']);
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage(), 'errors' => ['access_token' => [$e->getMessage()]]], 422);
            }
        } elseif ($data['enabled'] && blank($current['access_token'])) {
            return response()->json(['message' => 'Para activar los pagos en línea pega el Access Token.', 'errors' => ['access_token' => ['Falta el Access Token.']]], 422);
        }
        BillingConfig::save(BillingConfig::MP, $values, $request->user()->id);
        $saved = BillingConfig::mercadoPago();
        $this->audit->record('platform.payments_mp', ($saved['enabled'] ? 'Activó' : 'Desactivó').' los pagos en línea con Mercado Pago'.(filled($data['access_token'] ?? null) ? ' (clave nueva de la cuenta '.($saved['account']['name'] ?? '?').')' : ''), null, null, ['activa' => $saved['enabled'], 'cuenta' => $saved['account']['name'] ?? null, 'prueba' => $saved['account']['test'] ?? null]);

        return response()->json(['message' => $saved['enabled'] ? 'Pagos en línea activos con la cuenta '.($saved['account']['name'] ?? '').'.' : 'Guardado. Los pagos en línea están apagados: solo se ofrece la transferencia.']);
    }

    public function testMercadoPago(MercadoPago $mp): JsonResponse
    {
        $token = (string) BillingConfig::mercadoPago()['access_token'];
        if ($token === '') {
            return response()->json(['message' => 'Primero pega el Access Token.'], 422);
        }
        try {
            $account = $mp->describeAccount($token);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        BillingConfig::save(BillingConfig::MP, ['account' => $account], null);

        return response()->json(['message' => 'Conexión correcta: cuenta '.$account['name'].' ('.($account['country'] ?? '—').')'.($account['test'] ? ', de prueba.' : ', real.')]);
    }

    public function destroyMercadoPago(Request $request, MfaService $mfa): JsonResponse
    {
        if ($problem = $this->checkMfa($request, $mfa, 'desconectar Mercado Pago')) {
            return $problem;
        }
        BillingConfig::forget(BillingConfig::MP);
        $this->audit->record('platform.payments_mp', 'Desconectó la cuenta de Mercado Pago');

        return response()->json(['message' => 'Cuenta de Mercado Pago desconectada. Solo se ofrece la transferencia.']);
    }

    /** Facturación electrónica: para activarla hacen falta el token, el emisor completo y que Mifact los reconozca. */
    public function updateMifact(Request $request, Mifact $mifact, MfaService $mfa): JsonResponse
    {
        $series = ['string', 'size:4', 'regex:/^[A-Z0-9]{4}$/'];
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'token' => ['nullable', 'string', 'max:300'],
            'base_url' => ['required', 'url:https', 'max:300'],
            'issuer_ruc' => ['nullable', 'string', 'regex:/^\d{11}$/'],
            'issuer_name' => ['nullable', 'string', 'max:150'],
            'issuer_trade_name' => ['nullable', 'string', 'max:150'],
            'issuer_address' => ['nullable', 'string', 'max:255'],
            'issuer_ubigeo' => ['nullable', 'string', 'regex:/^\d{6}$/'],
            'series_factura' => ['required', ...$series, 'starts_with:F'],
            'series_boleta' => ['required', ...$series, 'starts_with:B'],
            'series_nota_factura' => ['required', ...$series, 'starts_with:F'],
            'series_nota_boleta' => ['required', ...$series, 'starts_with:B'],
            'first_number' => ['required', 'integer', 'min:1', 'max:99999999'],
        ], [
            'base_url.url' => 'La dirección del servicio debe empezar con https://.',
            'issuer_ruc.regex' => 'El RUC tiene 11 dígitos.',
            'issuer_ubigeo.regex' => 'El ubigeo tiene 6 dígitos (por ejemplo 150101 para Lima).',
            '*.size' => 'Cada serie tiene 4 caracteres (por ejemplo F001).',
            '*.starts_with' => 'Las series de facturas y sus notas empiezan con F; las de boletas y sus notas, con B.',
        ]);
        if ($problem = $this->checkMfa($request, $mfa, 'cambiar la facturación electrónica')) {
            return $problem;
        }
        $merged = array_merge(BillingConfig::mifact(), array_filter($data, fn ($v, $k) => ! ($k === 'token' && blank($v)), ARRAY_FILTER_USE_BOTH));
        if ($merged['enabled']) {
            $missing = array_keys(array_filter(['token' => $merged['token'], 'issuer_ruc' => $merged['issuer_ruc'], 'issuer_name' => $merged['issuer_name'], 'issuer_address' => $merged['issuer_address'], 'issuer_ubigeo' => $merged['issuer_ubigeo']], 'blank'));
            if ($missing !== []) {
                return response()->json(['message' => 'Para activar la facturación completa el token y los datos del emisor.', 'errors' => array_fill_keys($missing, ['Obligatorio para activar la facturación.'])], 422);
            }
            if (! Signups::validRuc((string) $merged['issuer_ruc'])) {
                return response()->json(['message' => 'El RUC del emisor no es válido.', 'errors' => ['issuer_ruc' => ['Revisa el RUC: el dígito verificador no coincide.']]], 422);
            }
            try {
                $mifact->test($merged);
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage(), 'errors' => ['token' => [$e->getMessage()]]], 422);
            }
        }
        $wasOn = BillingConfig::invoicingOn();
        BillingConfig::save(BillingConfig::MIFACT, $data, $request->user()->id);
        $on = BillingConfig::invoicingOn();
        $this->audit->record('platform.invoicing', $on ? ($wasOn ? 'Cambió los datos de la facturación electrónica' : 'Activó la facturación electrónica') : 'Dejó apagada la facturación electrónica', null, null, ['activa' => $on, 'emisor' => $merged['issuer_ruc'], 'series' => [$merged['series_factura'], $merged['series_boleta']]]);

        return response()->json(['message' => $on
            ? 'Facturación electrónica activa: los pagos que se confirmen desde ahora llevan su comprobante.'
            : 'Guardado. La facturación electrónica está apagada: los pagos no generan comprobante.']);
    }

    public function testMifact(Mifact $mifact): JsonResponse
    {
        try {
            return response()->json(['message' => $mifact->test(BillingConfig::mifact())]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function checkMfa(Request $request, MfaService $mfa, string $what): ?JsonResponse
    {
        $code = (string) $request->input('code', '');
        if ($code === '') {
            return response()->json(['message' => 'Escribe el código de tu app autenticadora.', 'errors' => ['code' => ['Escribe el código de tu app autenticadora.']]], 422);
        }
        if (! $mfa->verifyLogin($request->user(), $code)) {
            $this->audit->record('platform.payments_mfa_failed', "Código de segundo factor incorrecto al {$what}");

            return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }

        return null;
    }
}
