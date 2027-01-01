<?php

namespace App\Security\Throttle;

/**
 * D-199 — what is counted, and from when the wait starts. Waits grow (30 s → 15 min) and are
 * capped: nothing is ever locked for good, and a refused attempt never extends the wait.
 */
enum ThrottleRule: string
{
    /** One address trying one account. */
    case PAIR = 'pair';
    /** One account, whatever the address (distributed attack). Not applied to a device already known for this account. */
    case ACCOUNT = 'account';
    /** One address, whatever the account (password spraying). A whole hospital can share an address. */
    case ADDRESS = 'address';
    /** One known device trying its own account. */
    case DEVICE = 'device';
    /** One address presenting invalid invitation, refresh or Google tokens (only the invalid ones count). */
    case TOKEN = 'token';
    /** BL-115 — password links asked for one account (nobody's mailbox is flooded). */
    case RESET_ACCOUNT = 'reset-account';
    /** BL-115 — password links asked by one address. */
    case RESET_ADDRESS = 'reset-address';

    /** Failures allowed before the first wait. */
    public function free(): int
    {
        return match ($this) {
            self::PAIR, self::DEVICE => 5,
            self::ACCOUNT => 20,
            self::ADDRESS => 40,
            self::TOKEN => 60,
            self::RESET_ACCOUNT => 3,
            self::RESET_ADDRESS => 20,
        };
    }

    /** Seconds without any attempt after which the counter starts again from zero. */
    public function window(): int
    {
        return match ($this) {
            self::PAIR, self::DEVICE, self::ADDRESS, self::TOKEN, self::RESET_ACCOUNT, self::RESET_ADDRESS => 3600,
            self::ACCOUNT => 6 * 3600,
        };
    }

    public function wait(int $attempts): int
    {
        $over = $attempts - $this->free();

        return $over < 0 ? 0 : [30, 60, 120, 300, 900][min($over, 4)];
    }
}
