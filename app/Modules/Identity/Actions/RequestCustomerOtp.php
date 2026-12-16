<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Sms\SmsGateway;
use App\Modules\Identity\Sms\SmsNotSent;
use App\Shared\Http\Exceptions\TooManyRequests;
use App\Shared\Security\BlindIndex;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /public/auth/otp` (design § 6.1, § 8). Limits, counted from
 * `otp_challenges` so they hold across servers:
 *   - one new code per phone every 30 s (resend);
 *   - 3 codes per phone per 10 minutes, 10 per day;
 *   - per IP: `catapp.otp.per_ip_hour` per hour.
 * Issuing a new code retires the phone's earlier codes.
 */
final class RequestCustomerOtp
{
    public function __construct(private readonly SmsGateway $sms) {}

    public function __invoke(string $phoneE164, ?string $ip): OtpChallenge
    {
        /** @var array{length: int, ttl_seconds: int, resend_seconds: int, per_phone_10_min: int, per_phone_day: int, per_ip_hour: int} $cfg */
        $cfg = config('catapp.otp');
        $now = Carbon::now();
        $phoneHash = BlindIndex::hash($phoneE164);

        $latest = OtpChallenge::query()->where('phone_hash', $phoneHash)->latest('created_at')->latest('id')->first();
        if ($latest !== null && $latest->resend_at->isFuture()) {
            $wait = (int) ceil($now->diffInSeconds($latest->resend_at));
            throw new TooManyRequests("Wait {$wait} seconds before asking for a new code.", $wait);
        }

        $last10 = OtpChallenge::query()->where('phone_hash', $phoneHash)->where('created_at', '>', $now->copy()->subMinutes(10))->count();
        if ($last10 >= $cfg['per_phone_10_min']) {
            throw new TooManyRequests('Too many codes requested for this number. Try again in a few minutes.', 600);
        }

        $lastDay = OtpChallenge::query()->where('phone_hash', $phoneHash)->where('created_at', '>', $now->copy()->subDay())->count();
        if ($lastDay >= $cfg['per_phone_day']) {
            throw new TooManyRequests('Too many codes requested for this number today. Try again tomorrow.', 3600);
        }

        if ($ip !== null) {
            $fromIp = OtpChallenge::query()->where('ip', $ip)->where('created_at', '>', $now->copy()->subHour())->count();
            if ($fromIp >= $cfg['per_ip_hour']) {
                throw new TooManyRequests('Too many sign-in attempts from this network. Try again later.', 3600);
            }
        }

        $code = str_pad((string) random_int(0, (10 ** $cfg['length']) - 1), $cfg['length'], '0', STR_PAD_LEFT);

        $challenge = DB::transaction(function () use ($phoneHash, $phoneE164, $code, $now, $cfg, $ip): OtpChallenge {
            OtpChallenge::query()
                ->where('phone_hash', $phoneHash)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => $now]);

            $challenge = new OtpChallenge([
                'phone_hash' => $phoneHash,
                'phone_e164' => $phoneE164,
                'code_hash' => '',
                'expires_at' => $now->copy()->addSeconds($cfg['ttl_seconds']),
                'resend_at' => $now->copy()->addSeconds($cfg['resend_seconds']),
                'ip' => $ip,
            ]);
            $challenge->id = $challenge->newUniqueId();
            $challenge->code_hash = self::codeHash($challenge->id, $code);
            $challenge->save();

            return $challenge;
        });

        try {
            $this->sms->send($phoneE164, 'otp', ['code' => $code]);
        } catch (SmsNotSent $e) {
            // The code never reached the phone: drop it so it neither blocks an
            // immediate retry nor counts towards the per-phone limits.
            $challenge->delete();

            throw $e;
        }

        $challenge->plainCode = $code;

        return $challenge;
    }

    public static function codeHash(string $challengeId, string $code): string
    {
        return BlindIndex::hash('otp:'.$challengeId.':'.$code);
    }
}
