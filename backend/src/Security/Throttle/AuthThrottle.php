<?php

namespace App\Security\Throttle;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * D-199 (BL-005) — slows down repeated sign-in attempts.
 *
 * An unknown device is limited per account + address, per account and per address. A device that
 * already signed in to the account presents its device token: it has its own counter and is not
 * affected by the others, so an attacker can never keep the real person out (OWASP "device cookie").
 *
 * The rules apply identically to an address that matches no account: a 429 says nothing about it.
 */
final class AuthThrottle
{
    private const DEVICE_TTL = 180 * 86400;
    private const DEVICE_TOKENS = 5;

    public function __construct(
        private readonly AuthThrottleStore $store,
        #[Autowire(service: 'monolog.logger.auth')]
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    /**
     * Counts a password attempt.
     *
     * @param list<mixed> $deviceTokens tokens kept by the device, one per account that signed in on it
     * @return list<string> buckets to give back on success
     * @throws TooManyAttemptsException
     */
    public function login(Request $request, string $identifier, array $deviceTokens): array
    {
        $account = self::normalize($identifier);
        $address = $this->address($request);
        $device  = null;
        foreach (array_slice($deviceTokens, 0, self::DEVICE_TOKENS) as $token) {
            $device ??= is_string($token) ? $this->deviceId($token, $account) : null;
        }

        $rules = $device !== null
            ? [[ThrottleRule::DEVICE, $account . '|' . $device]]
            : [[ThrottleRule::ADDRESS, $address], [ThrottleRule::PAIR, $account . '|' . $address], [ThrottleRule::ACCOUNT, $account]];

        return $this->count($rules, $account, $address);
    }

    /**
     * Counts an INVALID token (invitation, refresh, Google). These tokens cannot be guessed: a valid one
     * is never refused, whatever the address did, since a whole hospital can share it.
     *
     * @throws TooManyAttemptsException
     */
    public function rejectedToken(Request $request): void
    {
        $address = $this->address($request);
        $this->count([[ThrottleRule::TOKEN, $address]], null, $address);
    }

    /**
     * BL-115 — counts a request for a password link. False: this account already got enough of them;
     * the caller answers exactly as usual, so nothing is revealed.
     *
     * @throws TooManyAttemptsException for the address only
     */
    public function passwordLink(Request $request, string $identifier): bool
    {
        $account = self::normalize($identifier);
        $address = $this->address($request);
        $this->count([[ThrottleRule::RESET_ADDRESS, $address]], null, $address);
        try {
            $this->count([[ThrottleRule::RESET_ACCOUNT, $account]], $account, $address);
        } catch (TooManyAttemptsException) {
            return false;
        }

        return true;
    }

    /**
     * BL-115 — counts a check of the current password by a signed-in person (an unlocked device left behind).
     *
     * @return list<string> @throws TooManyAttemptsException
     */
    public function currentPassword(Request $request, string $identifier): array
    {
        $account = self::normalize($identifier);

        return $this->count([[ThrottleRule::DEVICE, $account . '|current-password']], $account, $this->address($request));
    }

    /** BL-115 — the person has just proven who they are by e-mail: their waits are lifted. */
    public function recovered(Request $request, string $identifier): void
    {
        $account = self::normalize($identifier);
        $this->store->forget($this->bucket(ThrottleRule::ACCOUNT, $account));
        $this->store->forget($this->bucket(ThrottleRule::PAIR, $account . '|' . $this->address($request)));
    }

    /** @param list<string> $buckets */
    public function succeed(array $buckets): void
    {
        foreach ($buckets as $bucket) {
            // The person has proven who they are: their own counter restarts. The shared ones only lose this attempt.
            if (str_starts_with($bucket, ThrottleRule::PAIR->value . ':') || str_starts_with($bucket, ThrottleRule::DEVICE->value . ':')) {
                $this->store->forget($bucket);
            } else {
                $this->store->release($bucket);
            }
        }
        if (random_int(1, 50) === 1) {
            $this->store->purge();
        }
    }

    /** Lifts every wait on an account (support, command app:auth:unlock). */
    public function unlock(string $identifier): bool
    {
        return $this->store->forget($this->bucket(ThrottleRule::ACCOUNT, self::normalize($identifier))) > 0;
    }

    /** Proof, for this account only, that the device signed in once. Gives no access by itself. */
    public function issueDeviceToken(string $identifier, \DateTimeImmutable $now = new \DateTimeImmutable()): string
    {
        $body = bin2hex(random_bytes(16)) . '.' . ($now->getTimestamp() + self::DEVICE_TTL);

        return $body . '.' . $this->hash('device-token|' . self::normalize($identifier) . '|' . $body);
    }

    private function deviceId(string $token, string $account): ?string
    {
        if (preg_match('/^([0-9a-f]{32})\.(\d{10})\.([0-9a-f]{64})$/', $token, $m) !== 1) {
            return null;
        }
        $valid = hash_equals($this->hash("device-token|$account|$m[1].$m[2]"), $m[3]) && (int) $m[2] > time();

        return $valid ? $m[1] : null;
    }

    /**
     * @param list<array{ThrottleRule, string}> $rules
     * @return list<string>
     */
    private function count(array $rules, ?string $account, string $address): array
    {
        $counted = [];
        foreach ($rules as [$rule, $value]) {
            $bucket = $this->bucket($rule, $value);
            $result = $this->store->attempt($rule, $bucket);
            if ($result['retryAfter'] > 0) {
                // Refused: what was counted for this request is given back, the wait is not extended.
                array_map($this->store->release(...), $counted);
                throw new TooManyAttemptsException($result['retryAfter']);
            }
            $counted[] = $bucket;
            if ($result['blocked'] > 0) {
                $this->logger->warning('Tentatives de connexion suspectes', [
                    'event' => 'auth.throttled', 'rule' => $rule->value, 'attempts' => $result['attempts'], 'wait' => $result['blocked'],
                    'account' => $account === null ? null : substr($this->hash('log|' . $account), 0, 12), 'address' => $address,
                ]);
            }
        }

        return $counted;
    }

    private static function normalize(string $identifier): string
    {
        return mb_strtolower(trim($identifier));
    }

    /** The client address set by Traefik (framework.trusted_proxies); an IPv6 client counts as its /64 network. */
    private function address(Request $request): string
    {
        $ip = $request->getClientIp() ?? 'unknown';
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return inet_ntop(substr((string) inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
        }

        return $ip;
    }

    private function bucket(ThrottleRule $rule, string $value): string
    {
        return $rule->value . ':' . $this->hash($rule->value . '|' . $value);
    }

    private function hash(string $value): string
    {
        return hash_hmac('sha256', $value, 'auth-throttle|' . $this->secret);
    }
}
