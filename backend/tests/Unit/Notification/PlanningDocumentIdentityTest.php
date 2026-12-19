<?php

namespace App\Tests\Unit\Notification;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Notification\PlanningDocumentIdentity;
use PHPUnit\Framework\TestCase;

/**
 * BL-124 — a planning PDF stored before the business-timezone fix printed hours one hour early:
 * the same mission facts must now give another fingerprint, so DocumentStore::storeOnce() renders
 * a new document instead of attaching the erroneous bytes again (resend, recap, deploy retry);
 * the identity stays stable between two renderings of the new revision.
 */
final class PlanningDocumentIdentityTest extends TestCase
{
    public function test_the_rendering_revision_separates_the_documents_stored_before_the_timezone_fix(): void
    {
        $person = (new User())->setEmail('p@surgicalhub.test')->setFirstname('Paule')->setLastname('Instru-P');
        (new \ReflectionProperty($person, 'id'))->setValue($person, 20);
        $site = (new Hospital())->setName('Site fictif');
        $m = (new Mission())->setStatus(MissionStatus::ASSIGNED)->setType(MissionType::BLOCK)->setSite($site)
            ->setSurgeon((new User())->setEmail('s@surgicalhub.test')->setFirstname('Alain')->setLastname('Chirurgien-A'))
            ->setStartAt(new \DateTimeImmutable('2027-01-04 07:45', new \DateTimeZone('Europe/Brussels')))
            ->setEndAt(new \DateTimeImmutable('2027-01-04 18:00', new \DateTimeZone('Europe/Brussels')));
        (new \ReflectionProperty($m, 'id'))->setValue($m, 1258);
        $from = new \DateTimeImmutable('2027-01-01');
        $to = new \DateTimeImmutable('2027-01-31');

        $identity = PlanningDocumentIdentity::personal(PlanningDocumentIdentity::ROLE_INSTRUMENTIST, $person, $from, $to, [$m]);
        self::assertSame($identity, PlanningDocumentIdentity::personal(PlanningDocumentIdentity::ROLE_INSTRUMENTIST, $person, $from, $to, [$m]), 'stable');
        self::assertSame('planning_personal:INSTRUMENTIST:20:2027-01-01:2027-01-31', $identity['sourceKey'], 'same source: the new document supersedes the old one');

        // The fingerprint as computed before BL-124 (same facts, no rendering revision).
        $legacy = hash('sha256', (string) json_encode([
            'role' => 'INSTRUMENTIST', 'person' => [20, 'Paule', 'Instru-P'], 'from' => '2027-01-01', 'to' => '2027-01-31',
            'rows' => [['id' => 1258, 'start' => '2027-01-04 07:45', 'end' => '2027-01-04 18:00', 'type' => 'BLOCK', 'status' => 'ASSIGNED', 'site' => 'Site fictif', 'other' => ['Alain', 'Chirurgien-A']]],
        ], JSON_UNESCAPED_UNICODE));
        self::assertNotSame($legacy, $identity['fingerprint']);

        $global = PlanningDocumentIdentity::global(1, $from, $to, [$m]);
        $legacyGlobal = hash('sha256', (string) json_encode([[1258, '2027-01-04 07:45', '2027-01-04 18:00', 'ASSIGNED', 'Site fictif', null, null]], JSON_UNESCAPED_UNICODE));
        self::assertNotSame($legacyGlobal, $global['fingerprint']);
    }
}
