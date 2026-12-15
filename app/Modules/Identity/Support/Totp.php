<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use PragmaRX\Google2FA\Google2FA;

/** RFC 6238 TOTP (30-second steps, 6 digits, ±1 step of clock drift). */
final class Totp
{
    private const WINDOW = 1;

    public function __construct(private readonly Google2FA $engine = new Google2FA) {}

    public function newSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    public function provisioningUri(string $issuer, string $account, string $secret): string
    {
        return $this->engine->getQRCodeUrl($issuer, $account, $secret);
    }

    /**
     * Returns the accepted time step, or null when the code is wrong or was
     * already used (a step at or before $lastUsedStep is refused: no replay).
     */
    public function verify(string $secret, string $code, ?int $lastUsedStep): ?int
    {
        $result = $this->engine->verifyKeyNewer($secret, $code, $lastUsedStep ?? 0, self::WINDOW);

        return is_int($result) ? $result : null;
    }

    /** Current code; used by tests and the local CLI only. */
    public function currentCode(string $secret): string
    {
        return $this->engine->getCurrentOtp($secret);
    }
}
