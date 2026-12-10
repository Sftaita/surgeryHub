<?php

namespace App\Service\Availability;

use App\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * D-196 — serialises every path that creates or moves an engagement of an instrumentist.
 *
 * `SELECT id FROM user WHERE id IN (…) ORDER BY id FOR UPDATE` inside the CALLER's
 * transaction: two transactions engaging the same person (claim, assignment, reassignment,
 * relay, direct assignment, post-deploy addition, restoration, schedule change, draft
 * assignment, generation, deployment, declaration…) run one after the other, and the second
 * re-reads her engagements once the first has committed. Before D-196 each path only locked
 * its own mission row, so two overlapping missions could be given to the same person at the
 * same instant.
 *
 * Deterministic acquisition order (documented in docs/architecture.md §33, D-196):
 *   1. the business row first (mission, room slot, version…), then the instrumentists;
 *   2. several instrumentists in ONE statement, by ascending id (`ORDER BY id FOR UPDATE`):
 *      a batch (generation, draft editor, deployment) locks all its instrumentists up front,
 *      so two batches — or a batch and a single engagement — only ever WAIT for each other;
 *   3. a path engaging one person locks only her.
 * A transaction that would still add a person later (a loop of reassignments after an
 * absence) can, in theory, cross another one doing the reverse: InnoDB then breaks the cycle
 * by rolling one back — answered 409 like a lock wait longer than innodb_lock_wait_timeout,
 * never a partial write (the whole transaction is rolled back).
 *
 * It is a lock, not a check: the eligibility re-read that must follow it lives in
 * InstrumentistEngagementGuard, in the same transaction.
 */
final class InstrumentistScheduleLock
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @param User|int ...$instrumentists
     */
    public function acquire(User|int ...$instrumentists): void
    {
        $ids = [];
        foreach ($instrumentists as $instrumentist) {
            $id = $instrumentist instanceof User ? $instrumentist->getId() : $instrumentist;
            if ($id !== null && $id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return;
        }

        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('InstrumentistScheduleLock must be acquired inside the transaction that writes the engagement (D-196).');
        }

        sort($ids);
        try {
            $connection->fetchFirstColumn(
                'SELECT id FROM user WHERE id IN (?) ORDER BY id FOR UPDATE',
                [array_values($ids)],
                [ArrayParameterType::INTEGER],
            );
        } catch (LockWaitTimeoutException|DeadlockException) {
            throw new ConflictHttpException("Le planning de cet instrumentiste est en cours de modification : réessayez dans un instant.");
        }
    }
}
