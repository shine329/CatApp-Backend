<?php

use App\Shared\Models\IdempotencyKey;
use Illuminate\Support\Facades\Schedule;

// Design § 7: daily cleanup of expired idempotency keys (OTP/token cleanup follows).
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class]])->daily();
