<?php

use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;

/*
 * Three guards, two tables (design § 5.1):
 *   staff    – session cookie, `users` with workspace = internal  → /api/v1/admin/*
 *   partner  – session cookie, `users` with workspace = partner   → /api/v1/partner/*
 *   customer – Sanctum bearer token, `customer_accounts`          → /api/v1/app/*
 *
 * The session guards keep separate session keys, so a staff sign-in does not
 * authenticate the partner guard and vice versa. The customer guard accepts
 * only bearer tokens whose owner is a CustomerAccount.
 */
return [

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'staff'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    'guards' => [
        'staff' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'partner' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'customer' => [
            'driver' => 'sanctum',
            'provider' => 'customer_accounts',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => User::class,
        ],
        'customer_accounts' => [
            'driver' => 'eloquent',
            'model' => CustomerAccount::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
