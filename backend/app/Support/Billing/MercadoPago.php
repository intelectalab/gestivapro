<?php

namespace App\Support\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente de Mercado Pago (D-02, S14-4), escrito como el del ERP de cursos:
 *  - cobro automático con Suscripciones sin plan asociado (POST /preapproval, estado «pending»: la
 *    persona elige tarjeta, saldo o Yape en la página de Mercado Pago y autoriza los cobros);
 *  - pago único de un periodo con Checkout Pro (POST /checkout/preferences);
 *  - devoluciones (POST /v1/payments/{id}/refunds).
 * Los datos de la tarjeta nunca pasan por Sello de Software. Un aviso (webhook) solo dice «algo cambió»: el
 * pago siempre se vuelve a leer en Mercado Pago con nuestra clave antes de aplicarlo.
 */
class MercadoPago
{
    /** Activa y con clave: se ofrecen los pagos en línea (si no, solo la transferencia). */
    public function configured(): bool
    {
        return BillingConfig::paymentsOn();
    }

    public function sandbox(): bool
    {
        $mp = BillingConfig::mercadoPago();

        return str_starts_with((string) $mp['access_token'], 'TEST-') || (bool) ($mp['account']['test'] ?? false);
    }

    /**
     * De quién es la cuenta (antes de guardar la clave, como en el ERP de cursos).
     *
     * @return array{id: ?string, name: ?string, country: ?string, test: bool}
     */
    public function describeAccount(string $accessToken): array
    {
        $response = $this->send(fn () => $this->client($accessToken)->get('/users/me'));
        if ($response->status() === 401 || $response->status() === 403) {
            throw new RuntimeException('Mercado Pago no reconoce esa clave. Copia el «Access Token» de tu aplicación (Tus integraciones › Credenciales).');
        }
        $this->assertOk($response);

        return [
            'id' => filled($response->json('id')) ? (string) $response->json('id') : null,
            'name' => (string) ($response->json('nickname') ?: $response->json('email') ?: ''),
            'country' => $response->json('site_id'),
            // Las claves de prueba empiezan con TEST-; las de un usuario de prueba, con APP_USR- como las reales.
            'test' => str_starts_with($accessToken, 'TEST-') || str_starts_with((string) $response->json('nickname'), 'TESTUSER') || in_array('test_user', (array) $response->json('tags'), true),
        ];
    }

    /**
     * Suscripción de cobro automático. Devuelve el id y la página donde la persona la autoriza.
     *
     * @return array{id: string, url: string, status: string}
     */
    public function createSubscription(string $reference, string $reason, string $payerEmail, string $amount, string $cycle, string $backUrl): array
    {
        $response = $this->send(fn () => $this->client()->post('/preapproval', [
            'reason' => mb_substr($reason, 0, 200),
            'external_reference' => $reference,
            'payer_email' => $payerEmail,
            'back_url' => $backUrl,
            'status' => 'pending',
            'auto_recurring' => [
                'frequency' => $cycle === 'anual' ? 12 : 1,
                'frequency_type' => 'months',
                'transaction_amount' => (float) $amount,
                'currency_id' => config('billing.currency'),
            ],
        ]));
        $this->assertOk($response);

        return ['id' => (string) $response->json('id'), 'url' => (string) $response->json('init_point'), 'status' => (string) $response->json('status')];
    }

    /** @return array<string, mixed>|null */
    public function subscription(string $id): ?array
    {
        $response = $this->send(fn () => $this->client()->get('/preapproval/'.rawurlencode($id)));
        if ($response->status() === 404) {
            return null;
        }
        $this->assertOk($response);

        return $response->json();
    }

    /** Cambia el monto de los próximos cobros (subir o bajar de plan) o la cancela. */
    public function updateSubscription(string $id, array $changes): void
    {
        $this->assertOk($this->send(fn () => $this->client()->put('/preapproval/'.rawurlencode($id), $changes)));
    }

    /** @return array<string, mixed>|null cobro de una suscripción: preapproval_id, payment {id, status}… */
    public function authorizedPayment(string $id): ?array
    {
        $response = $this->send(fn () => $this->client()->get('/authorized_payments/'.rawurlencode($id)));
        if ($response->status() === 404) {
            return null;
        }
        $this->assertOk($response);

        return $response->json();
    }

    /**
     * Pago único (Checkout Pro). Devuelve el id de la preferencia y la página de pago.
     *
     * @param  array{return: string, webhook: string}  $urls
     * @return array{id: string, url: string}
     */
    public function createCheckout(string $reference, string $title, string $amount, array $urls, \DateTimeInterface $expiresAt): array
    {
        $secure = str_starts_with($urls['return'], 'https://');
        $response = $this->send(fn () => $this->client()->post('/checkout/preferences', array_filter([
            'items' => [['id' => $reference, 'title' => mb_substr($title, 0, 200), 'quantity' => 1, 'currency_id' => config('billing.currency'), 'unit_price' => (float) $amount]],
            'external_reference' => $reference,
            'back_urls' => ['success' => $urls['return'], 'pending' => $urls['return'], 'failure' => $urls['return']],
            // Mercado Pago solo vuelve solo a una dirección https (en local la persona vuelve con el botón).
            'auto_return' => $secure ? 'approved' : null,
            'notification_url' => str_starts_with($urls['webhook'], 'https://') ? $urls['webhook'] : null,
            'expires' => true,
            'expiration_date_to' => $expiresAt->format('Y-m-d\TH:i:s.vP'),
        ], fn ($v) => $v !== null)));
        $this->assertOk($response);

        return ['id' => (string) $response->json('id'), 'url' => (string) ($this->sandbox() ? ($response->json('sandbox_init_point') ?: $response->json('init_point')) : $response->json('init_point'))];
    }

    /** @return array<string, mixed>|null */
    public function payment(string $id): ?array
    {
        $response = $this->send(fn () => $this->client()->get('/v1/payments/'.rawurlencode($id)));
        if ($response->status() === 404) {
            return null;
        }
        $this->assertOk($response);

        return $response->json();
    }

    /** @return list<array<string, mixed>> pagos con esa referencia, el más reciente primero */
    public function paymentsFor(string $reference): array
    {
        $response = $this->send(fn () => $this->client()->get('/v1/payments/search', ['external_reference' => $reference, 'sort' => 'date_created', 'criteria' => 'desc']));
        $this->assertOk($response);

        return $response->json('results') ?? [];
    }

    public function refund(string $paymentId): string
    {
        $response = $this->send(fn () => $this->client()
            ->withHeaders(['X-Idempotency-Key' => "refund-{$paymentId}"])
            ->withBody('{}', 'application/json')
            ->post('/v1/payments/'.rawurlencode($paymentId).'/refunds'));
        $this->assertOk($response);

        return (string) $response->json('id');
    }

    /**
     * Firma del aviso (cabecera x-signature «ts=…,v1=…»): HMAC-SHA256 de «id:{data.id};request-id:{x-request-id};ts:{ts};»
     * con la clave secreta de notificaciones. Sin clave configurada no se puede revisar (en local); el pago igual
     * se lee en Mercado Pago.
     */
    public function validSignature(Request $request, string $id): bool
    {
        $secret = (string) BillingConfig::mercadoPago()['webhook_secret'];
        if ($secret === '') {
            return true;
        }
        $parts = [];
        foreach (explode(',', (string) $request->header('x-signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] = $value;
        }
        $manifest = 'id:'.strtolower($id).';request-id:'.$request->header('x-request-id').';ts:'.($parts['ts'] ?? '').';';

        return ($parts['v1'] ?? '') !== '' && hash_equals(hash_hmac('sha256', $manifest, $secret), $parts['v1']);
    }

    /** Medio de pago en palabras de Sello de Software. */
    public static function method(array $payment): string
    {
        return match (true) {
            ($payment['payment_method_id'] ?? null) === 'yape' => 'yape',
            in_array($payment['payment_type_id'] ?? null, ['credit_card', 'debit_card', 'prepaid_card'], true) => 'tarjeta',
            ($payment['payment_type_id'] ?? null) === 'account_money' => 'saldo',
            in_array($payment['payment_type_id'] ?? null, ['bank_transfer', 'atm', 'ticket'], true) => 'transferencia',
            default => 'otro',
        };
    }

    private function client(?string $accessToken = null): PendingRequest
    {
        if ($accessToken === null && ! $this->configured()) {
            throw new RuntimeException('Los pagos en línea no están activos. Puedes pagar por transferencia.');
        }

        return Http::baseUrl((string) config('billing.mercadopago.base_url'))
            ->withToken($accessToken ?? (string) BillingConfig::mercadoPago()['access_token'])
            ->acceptJson()
            ->asJson()
            ->withOptions(array_filter(['verify' => config('billing.ca_bundle')]))
            ->timeout((int) config('billing.mercadopago.timeout'));
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new RuntimeException('No pudimos conectar con Mercado Pago. Intenta de nuevo en unos minutos.');
        }
    }

    private function assertOk(Response $response): void
    {
        if ($response->failed()) {
            $detail = (string) ($response->json('message') ?? $response->json('error') ?? '');
            throw new RuntimeException('Mercado Pago no aceptó el pedido'.($detail !== '' ? " ({$detail})" : '').'. Intenta de nuevo o paga por transferencia.');
        }
    }
}
