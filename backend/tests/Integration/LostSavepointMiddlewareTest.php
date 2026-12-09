<?php

namespace App\Tests\Integration;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * D-196 (2026-12-09) — when MySQL has already rolled the whole transaction back (deadlock
 * victim), the nested `ROLLBACK TO SAVEPOINT` Doctrine sends must not replace the original
 * error with "SAVEPOINT … does not exist" (a 500 instead of the retryable 409).
 */
final class LostSavepointMiddlewareTest extends KernelTestCase
{
    public function test_rolling_back_to_a_savepoint_the_server_already_discarded_is_absorbed(): void
    {
        self::bootKernel();
        $conn = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $conn->beginTransaction();
        $conn->beginTransaction(); // SAVEPOINT DOCTRINE_2
        // What a deadlock does server-side: the whole transaction, savepoints included, is gone
        // (a fresh one is opened natively so that only the savepoint is missing for DBAL).
        $conn->getNativeConnection()->exec('ROLLBACK');
        $conn->getNativeConnection()->exec('START TRANSACTION');

        $conn->rollBack(); // ROLLBACK TO SAVEPOINT DOCTRINE_2 → 1305, absorbed
        $conn->rollBack(); // outermost ROLLBACK
        self::assertFalse($conn->isTransactionActive());
    }

    public function test_any_other_savepoint_error_still_surfaces(): void
    {
        self::bootKernel();
        $conn = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $this->expectException(DriverException::class);
        $conn->executeStatement('RELEASE SAVEPOINT D196_NEVER_CREATED');
    }
}
