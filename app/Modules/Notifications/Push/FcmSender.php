<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Push;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Firebase Cloud Messaging HTTP v1. The service account key comes from
 * `FIREBASE_SERVICE_ACCOUNT` (the JSON file's text, or that text in base64);
 * without it nothing is sent. Targets are Firebase installation ids.
 * Keys, access tokens, targets and message texts are never logged.
 */
final class FcmSender implements PushSender
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** Notification channel created by the app (MainActivity.kt). */
    private const CHANNEL = 'catapp_updates';

    /** @var array{project_id: string, client_email: string, private_key: string}|null */
    private readonly ?array $account;

    public function __construct(?string $serviceAccount)
    {
        $this->account = self::parse($serviceAccount);
    }

    public function enabled(): bool
    {
        return $this->account !== null;
    }

    public function send(string $target, string $title, string $body, array $data, string $tag): PushResult
    {
        if ($this->account === null) {
            return PushResult::Failed;
        }
        $url = "https://fcm.googleapis.com/v1/projects/{$this->account['project_id']}/messages:send";
        $message = ['message' => [
            'fid' => $target,
            'notification' => ['title' => $title, 'body' => $body],
            'data' => $data,
            'android' => [
                'priority' => 'HIGH',
                'notification' => ['channel_id' => self::CHANNEL, 'tag' => $tag],
            ],
        ]];

        try {
            $response = $this->post($url, $message);
            if ($response->status() === 401) {
                Cache::forget($this->cacheKey());
                $response = $this->post($url, $message);
            } elseif ($response->serverError()) {
                usleep(500_000);
                $response = $this->post($url, $message);
            }
        } catch (ConnectionException|RuntimeException $e) {
            Log::warning('Phone alert failed', ['error' => $e instanceof ConnectionException ? 'Firebase could not be reached' : $e->getMessage()]);

            return PushResult::Failed;
        }

        if ($response->successful()) {
            return PushResult::Sent;
        }
        $code = self::errorCode($response);
        if (in_array($code, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true)) {
            return PushResult::Gone;
        }
        Log::warning('Phone alert failed', ['status' => $response->status(), 'code' => $code]);

        return PushResult::Failed;
    }

    /** @param array<string, mixed> $message */
    private function post(string $url, array $message): Response
    {
        return Http::withToken($this->accessToken())->acceptJson()->timeout(8)->post($url, $message);
    }

    private function accessToken(): string
    {
        $cached = Cache::get($this->cacheKey());
        if (is_string($cached)) {
            return $cached;
        }
        assert($this->account !== null);
        $now = time();
        $unsigned = self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            .'.'.self::base64Url((string) json_encode([
                'iss' => $this->account['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (! @openssl_sign($unsigned, $signature, $this->account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The private key in FIREBASE_SERVICE_ACCOUNT cannot be used.');
        }

        $response = Http::asForm()->acceptJson()->timeout(8)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned.'.'.self::base64Url($signature),
        ]);
        $token = $response->json('access_token');
        if ($response->failed() || ! is_string($token)) {
            throw new RuntimeException("Google refused the service account (HTTP {$response->status()}).");
        }
        $expiresIn = $response->json('expires_in');
        Cache::put($this->cacheKey(), $token, max(60, (is_int($expiresIn) ? $expiresIn : 3600) - 300));

        return $token;
    }

    private function cacheKey(): string
    {
        return 'fcm-access-token:'.hash('sha256', $this->account['private_key'] ?? '');
    }

    private static function errorCode(Response $response): ?string
    {
        foreach ((array) $response->json('error.details') as $detail) {
            if (is_array($detail) && is_string($detail['errorCode'] ?? null)) {
                return $detail['errorCode'];
            }
        }
        $status = $response->json('error.status');

        return is_string($status) ? $status : null;
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** @return array{project_id: string, client_email: string, private_key: string}|null */
    private static function parse(?string $raw): ?array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $json = json_decode($raw, true) ?? json_decode((string) base64_decode($raw, true), true);
        $id = is_array($json) ? ($json['project_id'] ?? null) : null;
        $email = is_array($json) ? ($json['client_email'] ?? null) : null;
        $key = is_array($json) ? ($json['private_key'] ?? null) : null;
        if (! is_string($id) || ! is_string($email) || ! is_string($key)) {
            Log::warning('FIREBASE_SERVICE_ACCOUNT is not a service account key: phone alerts are off.');

            return null;
        }

        return ['project_id' => $id, 'client_email' => $email, 'private_key' => $key];
    }
}
