<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // API de GitHub para leer los repositorios de los proyectos (S3). Se cambia solo para GitHub Enterprise.
    // S10: OSV, base pública de vulnerabilidades (solo se envían nombre y versión de los componentes).
    'osv' => [
        'url' => env('OSV_URL', 'https://api.osv.dev'),
    ],

    // S7a: antivirus (ClamAV) para los archivos que se suben.
    'clamav' => [
        'host' => env('CLAMAV_HOST', '127.0.0.1'),
        'port' => (int) env('CLAMAV_PORT', 3310),
        'timeout' => (float) env('CLAMAV_TIMEOUT', 5),
    ],

    'github' => [
        'api' => env('GITHUB_API_URL', 'https://api.github.com'),
    ],

    // Inteligencia pública de vulnerabilidades (S4): EPSS de FIRST y catálogo KEV de CISA.
    'intel' => [
        'epss' => env('INTEL_EPSS_URL', 'https://epss.empiricalsecurity.com/epss_scores-current.csv.gz'),
        'kev' => env('INTEL_KEV_URL', 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // S38 · Proveedores de IA «locales» (direcciones internas): solo en instalaciones dedicadas.
    'ai' => [
        'allow_local' => (bool) env('AI_ALLOW_LOCAL', false),
        // S51 (OPI-02): esperas (segundos) antes de reintentar una respuesta 429 en la cola de IA.
        'retry_waits' => array_map('intval', explode(',', (string) env('AI_RETRY_WAITS', '60,120'))),
    ],

];
