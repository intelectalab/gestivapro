<?php

/*
 * S14 · Venta del SaaS: registro, prueba gratuita, planes, cobro con Mercado Pago (D-02) y
 * comprobantes electrónicos SUNAT con Mifact (D-03).
 *
 * Las cuentas (claves de Mercado Pago, token de Mifact, emisor, series y datos de transferencia) NO van
 * aquí: las conecta el superadministrador en Plataforma › Negocio y planes › Cobros y facturación y se
 * guardan cifradas en la base (App\Support\Billing\BillingConfig). Aquí queda solo lo técnico.
 */

return [
    // S14-2: días de prueba y avisos.
    'trial_days' => 14,
    'trial_warn_days' => 3,
    // S14-4: días con el pago atrasado antes de pasar a solo lectura.
    'grace_days' => 15,
    // S14-2 y S14-6: cuándo se borra una organización que no pagó o que cerró su cuenta.
    'expired_delete_days' => 90,
    'expired_warn_days' => [30, 7],
    'closed_delete_days' => 30,
    // S14-3: aviso al acercarse al límite del plan.
    'warn_percent' => 80,
    // Una orden de pago por periodo (Checkout Pro) que no se paga vence.
    'order_expiration_days' => 3,

    // Precios con IGV incluido (S14-5).
    'igv_percent' => 18,
    'currency' => 'PEN',

    'mercadopago' => [
        'base_url' => env('MERCADOPAGO_BASE_URL', 'https://api.mercadopago.com'),
        'timeout' => 20,
    ],

    'mifact' => [
        'timeout' => 60,
        'pdf_format' => '001', // 001 A4 · 002 A5 · 004 ticket 80 mm
        'sale_point' => env('MIFACT_SALE_POINT', 'taskflow'),
        // Reintentos de un comprobante que no se pudo enviar: minutos de espera entre cada uno.
        'retry_minutes' => [5, 15, 60, 180, 720],
    ],

    // Archivo de autoridades de certificados para HTTPS. En Linux no hace falta (usa el del sistema); en un PHP
    // de Windows sin cacert configurado, apuntar a uno (por ejemplo C:/xampp/apache/bin/curl-ca-bundle.crt).
    'ca_bundle' => env('HTTP_CA_BUNDLE'),

];
