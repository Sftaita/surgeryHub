<?php

namespace App\Doctrine\Middleware;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * D-196 (2026-12-09) — keeps a deadlock a deadlock.
 *
 * When InnoDB breaks a deadlock it rolls back the victim's WHOLE transaction, savepoints
 * included. If that happens inside a nested transaction (an ORM flush inside a service
 * transaction), Doctrine then sends `ROLLBACK TO SAVEPOINT DOCTRINE_n`, which fails with
 * MySQL 1305 "SAVEPOINT … does not exist" — and that error REPLACED the deadlock: the client
 * got a 500 instead of the retryable 409 (seen under concurrent generations, recette D-196).
 *
 * Only that exact case is absorbed: rolling back to a savepoint the server already discarded
 * together with the whole transaction has nothing left to undo. The original exception keeps
 * propagating, and the outermost ROLLBACK still runs. Any other statement or error is
 * untouched.
 */
#[AsMiddleware]
final class LostSavepointMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): Connection
            {
                return new class (parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function exec(string $sql): int
                    {
                        try {
                            return parent::exec($sql);
                        } catch (DriverException $e) {
                            if (LostSavepointMiddleware::isLostSavepointRollback($sql, $e)) {
                                return 0;
                            }
                            throw $e;
                        }
                    }
                };
            }
        };
    }

    public static function isLostSavepointRollback(string $sql, DriverException $e): bool
    {
        return $e->getCode() === 1305 && preg_match('/^\s*ROLLBACK\s+TO\s+SAVEPOINT\s/i', $sql) === 1;
    }
}
