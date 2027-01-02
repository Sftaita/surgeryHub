<?php

namespace App\Security\Throttle;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Psr\Clock\ClockInterface;

/**
 * D-199 — attempt counters in the database: atomic (parallel requests cannot slip through together),
 * shared by every PHP process, kept across deployments. Own short statements, in autocommit.
 */
class AuthThrottleStore
{
    private const FORMAT = 'Y-m-d H:i:s';
    private const KEEP_SECONDS = 86400;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Counts one attempt BEFORE the credentials are checked; a success gives it back (release()).
     *
     * @return array{retryAfter: int, attempts: int, blocked: int} retryAfter > 0: refused, nothing counted
     */
    public function attempt(ThrottleRule $rule, string $bucket): array
    {
        for ($try = 1; ; ++$try) {
            try {
                return $this->countOne($rule, $bucket);
            } catch (RetryableException $e) {
                if ($try === 3) {
                    throw $e;
                }
            }
        }
    }

    /** @return array{retryAfter: int, attempts: int, blocked: int} */
    private function countOne(ThrottleRule $rule, string $bucket): array
    {
        $now = $this->clock->now();

        return $this->connection->transactional(function (Connection $c) use ($rule, $bucket, $now): array {
            $at = $now->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
            // Takes the row lock, existing or not: concurrent attempts on a bucket are serialized here.
            $c->executeStatement('INSERT INTO auth_throttle (bucket, attempts, last_attempt_at) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE attempts = attempts', [$bucket, $at]);
            $row = $c->fetchAssociative('SELECT attempts, last_attempt_at, blocked_until FROM auth_throttle WHERE bucket = ? FOR UPDATE', [$bucket]);

            $utc = static fn (?string $v): int => $v === null ? 0 : (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))->getTimestamp();
            $left = $utc($row['blocked_until']) - $now->getTimestamp();
            if ($left > 0) {
                return ['retryAfter' => $left, 'attempts' => (int) $row['attempts'], 'blocked' => 0];
            }

            $expired  = $now->getTimestamp() - $utc($row['last_attempt_at']) > $rule->window();
            $attempts = ($expired ? 0 : (int) $row['attempts']) + 1;
            $wait     = $rule->wait($attempts);
            $c->executeStatement('UPDATE auth_throttle SET attempts = ?, last_attempt_at = ?, blocked_until = ? WHERE bucket = ?', [
                $attempts, $at, $wait === 0 ? null : $now->modify("+$wait seconds")->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT), $bucket,
            ]);

            return ['retryAfter' => 0, 'attempts' => $attempts, 'blocked' => $wait];
        });
    }

    /**
     * BL-146 — rank, within the current hour, of a wait that just opened: atomic, every PHP process counts together.
     * One row per hour, removed with the others.
     */
    public function rankOfWait(): int
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $this->connection->executeStatement(
            'INSERT INTO auth_throttle (bucket, attempts, last_attempt_at) VALUES (?, LAST_INSERT_ID(1), ?) ON DUPLICATE KEY UPDATE attempts = LAST_INSERT_ID(attempts + 1), last_attempt_at = VALUES(last_attempt_at)',
            ['waits:' . $now->format('Y-m-d\TH'), $now->format(self::FORMAT)],
        );

        return (int) $this->connection->fetchOne('SELECT LAST_INSERT_ID()');
    }

    /** The attempt was legitimate: it no longer counts. */
    public function release(string $bucket): void
    {
        $this->connection->executeStatement('UPDATE auth_throttle SET attempts = GREATEST(attempts - 1, 0), blocked_until = NULL WHERE bucket = ?', [$bucket]);
    }

    public function forget(string $bucket): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM auth_throttle WHERE bucket = ?', [$bucket]);
    }

    public function purge(): int
    {
        $limit = $this->clock->now()->modify(sprintf('-%d seconds', self::KEEP_SECONDS))->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);

        return (int) $this->connection->executeStatement('DELETE FROM auth_throttle WHERE last_attempt_at < ?', [$limit]);
    }
}
