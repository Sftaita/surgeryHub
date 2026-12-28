<?php

namespace App\Tests\Integration;

use App\Entity\FreeSchedulePost;
use App\Entity\Hospital;
use App\Entity\RecurrenceRule;
use App\Entity\ShiftPeriodConfig;
use App\Entity\User;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Enum\ShiftPeriod;
use App\Service\AuditService;
use App\Service\FreeSchedulePostService;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * D-194 — the materialization of a free post's occurrences on REAL distinct MySQL connections:
 *
 * 1. A materialization blocks on the post lock held by another, uncommitted one (never two
 *    synchronisations interleaved) — the waiting one times out instead of reading stale rows.
 * 2. Once the first has committed, a second one from another connection (its in-memory post
 *    possibly stale) creates nothing: no duplicate, ever.
 * 3. The database itself refuses a second occurrence of the same post on the same date (UNIQUE).
 */
final class FreePostMaterializationConcurrencyTest extends KernelTestCase
{
    private const LOCK_TIMEOUT_SECONDS = 2;

    private EntityManagerInterface $em;
    private ?int $siteId = null;
    private ?int $userId = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        $c = $this->em->getConnection();
        if ($this->siteId !== null) {
            $c->executeStatement('DELETE FROM released_operating_room_slot WHERE site_id = ?', [$this->siteId]);
            $c->executeStatement('DELETE FROM free_schedule_post WHERE site_id = ?', [$this->siteId]);
            $c->executeStatement('DELETE FROM shift_period_config WHERE site_id = ?', [$this->siteId]);
            $c->executeStatement('DELETE FROM hospital WHERE id = ?', [$this->siteId]);
        }
        if ($this->userId !== null) {
            $c->executeStatement('DELETE FROM user WHERE id = ?', [$this->userId]);
        }
        parent::tearDown();
    }

    public function test_concurrent_materializations_are_serialized_and_never_duplicate(): void
    {
        $postId = $this->freePost();

        $emA = $this->freshEntityManager();
        $emB = $this->freshEntityManager();
        $emB->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_TIMEOUT_SECONDS);

        // B reads the post BEFORE A locks it (stale copy, like a concurrent cron + manager edit).
        $postB = $emB->find(FreeSchedulePost::class, $postId);

        // A holds the post lock, uncommitted.
        $emA->getConnection()->beginTransaction();
        $emA->lock($emA->find(FreeSchedulePost::class, $postId), LockMode::PESSIMISTIC_WRITE);

        try {
            $this->serviceFor($emB)->materialize($postB);
            self::fail('A materialization must wait on the post lock held by another one.');
        } catch (LockWaitTimeoutException) {
            // expected: serialized, never interleaved
        } finally {
            $emA->getConnection()->rollBack();
        }

        $this->serviceFor($emA)->materialize($emA->find(FreeSchedulePost::class, $postId));
        $countAfterA = $this->occurrenceCount($postId);
        self::assertGreaterThan(0, $countAfterA);

        $impact = $this->serviceFor($emB)->materialize($postB);
        self::assertSame(0, $impact['created']);
        self::assertSame($countAfterA, $this->occurrenceCount($postId));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM (SELECT occurrence_date FROM released_operating_room_slot WHERE free_post_id = ? GROUP BY occurrence_date HAVING COUNT(*) > 1) d', [$postId]));

        $emA->getConnection()->close();
        $emB->getConnection()->close();
    }

    public function test_the_database_refuses_a_second_occurrence_of_the_same_post_on_the_same_date(): void
    {
        $postId = $this->freePost();
        $this->serviceFor($this->em)->materialize($this->em->find(FreeSchedulePost::class, $postId));
        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM released_operating_room_slot WHERE free_post_id = ? LIMIT 1', [$postId]);
        unset($row['id']);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->getConnection()->insert('released_operating_room_slot', $row);
    }

    private function freePost(): int
    {
        $site = (new Hospital())->setName('Concurrency free post ' . bin2hex(random_bytes(3)));
        $user = (new User())->setEmail('free-post-cc-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles(['ROLE_MANAGER'])->setActive(true)->setPassword('x');
        $this->em->persist($site);
        $this->em->persist($user);
        $this->em->persist((new ShiftPeriodConfig())->setSite($site)->setPeriod(ShiftPeriod::JOURNEE)
            ->setStartTime(new \DateTimeImmutable('08:00'))->setEndTime(new \DateTimeImmutable('18:00')));
        $rule = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::WEEKLY)->setInterval(1)->setWeekdays([1, 3, 5])
            ->setAnchorDate(new \DateTimeImmutable('today'))->setMonthWeeks([])->setWeekPattern(RecurrenceWeekPattern::EVERY_WEEK);
        $post = (new FreeSchedulePost())->setTitle('Concurrence')->setSite($site)->setPeriod(ShiftPeriod::JOURNEE)
            ->setStartTime(new \DateTimeImmutable('1970-01-01 08:00'))->setEndTime(new \DateTimeImmutable('1970-01-01 18:00'))
            ->setRecurrence($rule)->setStartDate(new \DateTimeImmutable('today'))->setCreatedBy($user);
        $this->em->persist($post);
        $this->em->flush();
        $this->siteId = $site->getId();
        $this->userId = $user->getId();

        return (int) $post->getId();
    }

    private function occurrenceCount(int $postId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM released_operating_room_slot WHERE free_post_id = ?', [$postId]);
    }

    private function freshEntityManager(): EntityManagerInterface
    {
        return new EntityManager(
            \Doctrine\DBAL\DriverManager::getConnection($this->em->getConnection()->getParams()),
            $this->em->getConfiguration(),
        );
    }

    private function serviceFor(EntityManagerInterface $em): FreeSchedulePostService
    {
        return new FreeSchedulePostService($em, new AuditService($em));
    }
}
