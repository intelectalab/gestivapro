<?php

/*
 * S14 · Venta del SaaS: registro, prueba gratuita, planes, cobro con Mercado Pago (D-02) y
 * comprobantes electrónicos SUNAT con Mifact (D-03).
 *
 * Las claves van solo en .env (nunca en el código ni en los documentos). Sin clave de Mercado Pago
 * el botón «Ir a pagar» explica que la pasarela no está configurada; sin token de Mifact el pago
 * se confirma igual y el comprobante queda «Pendiente» hasta que se configure (se reintenta solo).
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
        'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
        'public_key' => env('MERCADOPAGO_PUBLIC_KEY'),
        // Clave secreta de las notificaciones (Tus integraciones › Webhooks). Con ella se rechaza todo aviso sin firma válida.
        'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
        'timeout' => 20,
    ],

    'mifact' => [
        // Demo: https://demo.mifact.net.pe/api/invoiceService.svc/ (github.com/mifact/apijson). Producción: la URL que entrega Mifact.
        'base_url' => env('MIFACT_BASE_URL', 'https://demo.mifact.net.pe/api/invoiceService.svc/'),
        'token' => env('MIFACT_TOKEN'),
        'timeout' => 60,
        'pdf_format' => '001', // 001 A4 · 002 A5 · 004 ticket 80 mm
        'sale_point' => env('MIFACT_SALE_POINT', 'taskflow'),
        // Reintentos de un comprobante que no se pudo enviar: minutos de espera entre cada uno.
        'retry_minutes' => [5, 15, 60, 180, 720],
    ],

    // Emisor de los comprobantes (la empresa que vende TaskFlow Audit).
    'issuer' => [
        'ruc' => env('BILLING_ISSUER_RUC', '20100100100'),
        'name' => env('BILLING_ISSUER_NAME', 'empresa demo'),
        'trade_name' => env('BILLING_ISSUER_TRADE_NAME', 'TaskFlow Audit'),
        'address' => env('BILLING_ISSUER_ADDRESS', 'avenida abcd'),
        'ubigeo' => env('BILLING_ISSUER_UBIGEO', '150101'),
    ],

    // Series de los comprobantes (S14: las decido yo; se cambian en .env si Mifact asigna otras).
    'series' => [
        'factura' => env('BILLING_SERIES_FACTURA', 'F001'),
        'boleta' => env('BILLING_SERIES_BOLETA', 'B001'),
        'nota_factura' => env('BILLING_SERIES_NOTA_FACTURA', 'FC01'),
        'nota_boleta' => env('BILLING_SERIES_NOTA_BOLETA', 'BC01'),
    ],
    // Primer número de cada serie. En producción 1; en el demo de Mifact (compartido por todos) un número alto evita choques.
    'first_number' => (int) env('BILLING_FIRST_NUMBER', 1),

    // Archivo de autoridades de certificados para HTTPS. En Linux no hace falta (usa el del sistema); en un PHP
    // de Windows sin cacert configurado, apuntar a uno (por ejemplo C:/xampp/apache/bin/curl-ca-bundle.crt).
    'ca_bundle' => env('HTTP_CA_BUNDLE'),

    // Cuenta para transferencias (texto que ve el cliente; lo edita el superadministrador en Negocio y planes).
    'transfer_instructions' => env('BILLING_TRANSFER_INSTRUCTIONS', ''),
];
