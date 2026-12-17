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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // IA (ADR 0002). A chave só existe no .env de cada ambiente (DAD-04).
    'gemini' => [
        'key' => env('GEMINI_API_KEY', ''),
        'url' => env('GEMINI_API_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'models' => [
            // O gemini-3.8-flash e o gemini-3.5-flash travaram ou deram 503 em 17/12/2026
            // (ADR 0008). Antes de trocar o padrão, teste o modelo com `ai:compare`.
            'strong' => env('GEMINI_MODEL_STRONG', 'gemini-3.7-flash'),
            'light' => env('GEMINI_MODEL_LIGHT', 'gemini-3.5-flash-lite'),
        ],
        // Modelos tentados em ordem quando o principal falha (ADR 0008), separados
        // por vírgula. Cada um deve existir na conta: confira com a lista de modelos.
        'fallback_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('GEMINI_FALLBACK_MODELS', 'gemini-3.1-flash-lite'))))),
        // Segundos por chamada. Curto de propósito: um modelo que trava deve ceder
        // a vez ao próximo, e o job inteiro precisa caber no timeout da fila.
        'timeout' => (int) env('GEMINI_TIMEOUT', 60),
    ],

];
