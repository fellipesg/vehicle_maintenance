<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * Login social pelo navegador no app (Google, Facebook, X). Desligado até existir login nativo
     * com retorno ao app; enquanto isso a API responde OAUTH_NOT_CONFIGURED.
     */
    'mobile_oauth_enabled' => (bool) env('MOBILE_OAUTH_ENABLED', false),

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
        /*
         * Clientes OAuth aceitos como audiência do ID token do login nativo (POST /api/v1/auth/google).
         * O app pede o token com o cliente Web como serverClientId, então ele é a audiência esperada.
         */
        /*
         * Cliente OAuth do botão "Continuar com o Google" das telas de login da web (Google Identity
         * Services). É o mesmo cliente Web que já é audiência do token do app; a origem
         * https://revisalog.com.br precisa estar em "Origens JavaScript autorizadas" no console.
         * Vazio, o botão não aparece.
         */
        'web_client_id' => env('GOOGLE_WEB_CLIENT_ID', '61844221484-b7jtd51c4apn6m9dauah8p7mqhis37e6.apps.googleusercontent.com'),
        'token_audiences' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'GOOGLE_TOKEN_AUDIENCES',
            '61844221484-b7jtd51c4apn6m9dauah8p7mqhis37e6.apps.googleusercontent.com',
        ))))),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI'),
    ],

    'twitter' => [
        'client_id' => env('TWITTER_CLIENT_ID'),
        'client_secret' => env('TWITTER_CLIENT_SECRET'),
        'redirect' => env('TWITTER_REDIRECT_URI'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID', 'br.com.revisalog.app'),
        /*
         * Login com a Apple na web (Sign in with Apple JS): o Services ID do Apple Developer, que é
         * a audiência do token emitido no navegador, e a URL de retorno cadastrada nele. Sem o
         * Services ID o botão da Apple simplesmente não aparece nas telas de login.
         */
        'web_client_id' => env('APPLE_WEB_CLIENT_ID'),
        'web_redirect_uri' => env('APPLE_WEB_REDIRECT_URI'),
    ],

    'google_analytics' => [
        'measurement_id' => env('GA_MEASUREMENT_ID'),
    ],

    'google_adsense' => [
        'client' => env('ADSENSE_CLIENT_ID'),
        'slots' => [
            'blog_article' => env('ADSENSE_SLOT_BLOG_ARTICLE'),
        ],
    ],

    'sentry_webhook' => [
        'client_secret' => env('SENTRY_WEBHOOK_CLIENT_SECRET'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'alerts_chat_id' => env('TELEGRAM_ALERTS_CHAT_ID'),
    ],

    /*
    | Senha das contas permanentes de revisão entregues ao Google Play
    | (PlayReviewAccountsSeeder). Fora do repositório, de propósito.
    */
    'play_review' => [
        'password' => env('PLAY_REVIEW_PASSWORD'),
    ],

];
