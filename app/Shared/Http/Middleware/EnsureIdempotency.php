<?php

declare(strict_types=1);

namespace App\Shared\Http\Middleware;

use App\Shared\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `Idempotency-Key` (design § 5.2). Stored for 24 h per (actor, route, key):
 *
 *  - first request: runs, and a successful (2xx) response is stored;
 *  - repeat with the same body: the stored response is returned with
 *    `Idempotent-Replayed: true`, the action does not run again;
 *  - repeat with a different body: 422;
 *  - repeat while the first is still running: 409;
 *  - an error response (4xx/5xx) is not stored, so the client can correct
 *    the request and retry with the same key.
 *
 * Route usage: `->middleware('idempotent')` (key optional) or
 * `->middleware('idempotent:required')`. Put it after the auth middleware so
 * the actor is known.
 */
final class EnsureIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public const REPLAYED_HEADER = 'Idempotent-Replayed';

    public const TTL_HOURS = 24;

    /** A stuck "in progress" row older than this no longer blocks retries. */
    private const LOCK_SECONDS = 60;

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $key = $request->headers->get(self::HEADER);

        if ($key === null || $key === '') {
            if ($mode === 'required') {
                throw new HttpException(400, 'Send an Idempotency-Key header with this request.');
            }

            return $next($request);
        }

        if (preg_match('/^[\x21-\x7E]{8,255}$/', $key) !== 1) {
            throw new HttpException(400, 'Idempotency-Key must be 8–255 visible ASCII characters.');
        }

        $actor = $this->actor($request);
        $route = $request->method().' '.($request->route()?->uri() ?? $request->path());
        $fingerprint = $this->fingerprint($request);

        $existing = IdempotencyKey::query()
            ->where('actor', $actor)
            ->where('route', $route)
            ->where('key', $key)
            ->first();

        if ($existing !== null && $existing->expires_at->isPast()) {
            $existing->delete();
            $existing = null;
        }

        if ($existing !== null) {
            return $this->answerRepeat($existing, $fingerprint);
        }

        try {
            $record = IdempotencyKey::query()->create([
                'actor' => $actor,
                'route' => $route,
                'key' => $key,
                'fingerprint' => $fingerprint,
                'expires_at' => Carbon::now()->addHours(self::TTL_HOURS),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new HttpException(409, 'A request with this Idempotency-Key is still being processed.');
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $record->delete();

            throw $e;
        }

        // Only successful outcomes are remembered. A rejected request (422,
        // 409, 5xx …) changed nothing, so the client may fix it and retry with
        // the same key.
        if (! $response->isSuccessful()) {
            $record->delete();

            return $response;
        }

        $record->forceFill([
            'response_status' => $response->getStatusCode(),
            'response_body' => (string) $response->getContent(),
            'response_headers' => array_filter([
                'Content-Type' => $response->headers->get('Content-Type'),
                'Location' => $response->headers->get('Location'),
            ]),
        ])->save();

        return $response;
    }

    private function answerRepeat(IdempotencyKey $existing, string $fingerprint): Response
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw new HttpException(422, 'This Idempotency-Key was already used for a different request.');
        }

        if ($existing->response_status === null) {
            if ($existing->created_at !== null && $existing->created_at->diffInSeconds(Carbon::now()) > self::LOCK_SECONDS) {
                $existing->delete();
            }

            throw new HttpException(409, 'A request with this Idempotency-Key is still being processed.');
        }

        $response = new Response($existing->response_body ?? '', $existing->response_status);
        foreach ($existing->response_headers ?? [] as $name => $value) {
            $response->headers->set($name, $value);
        }
        $response->headers->set(self::REPLAYED_HEADER, 'true');

        return $response;
    }

    private function actor(Request $request): string
    {
        $user = $request->user();
        if ($user !== null) {
            return class_basename($user).':'.(string) $user->getAuthIdentifier();
        }

        return 'guest:'.($request->ip() ?? 'unknown');
    }

    private function fingerprint(Request $request): string
    {
        $parts = [
            'body' => $request->isJson() ? $request->json()->all() : $request->except(array_keys($request->allFiles())),
            'files' => [],
        ];

        foreach (Arr::dot($request->allFiles()) as $name => $file) {
            if ($file instanceof UploadedFile) {
                $parts['files'][$name] = hash_file('sha256', $file->getRealPath()) ?: '';
            }
        }

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }
}
