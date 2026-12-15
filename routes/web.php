<?php

use Illuminate\Support\Facades\Route;

// API-only application. The console and the mobile app call /api/v1/*;
// /sanctum/csrf-cookie is registered by Sanctum and /up by the framework.
Route::get('/', fn () => response()->json(['name' => 'CatApp API', 'version' => 'v1']));
