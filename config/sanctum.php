<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

return [

    /*
     * Console origins that receive the SPA session cookie. The console routes
     * run the `web` middleware group (session + XSRF) themselves, so this list
     * only matters to Sanctum's own helpers.
     */
    'stateful' => explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', 'localhost,localhost:4200,127.0.0.1,127.0.0.1:4200')),

    /*
     * Empty on purpose: the `customer` guard (driver sanctum) must accept only
     * bearer tokens, never fall back to a console session.
     */
    'guard' => [],

    /*
     * Token expiry is set per token (`expires_at`, 60-day sliding window for
     * mobile devices), so there is no global expiry.
     */
    'expiration' => null,

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', 'catapp_'),

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
