<?php

namespace App\Tests\Unit\Enum;

use App\Enum\RepresentativePresenceRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** D-193 — la réponse enregistrée est exposée telle quelle ; NULL n'est jamais une absence. */
final class RepresentativePresenceRecordTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'présent enregistré' => [true, RepresentativePresenceRecord::PRESENT];
        yield 'absent enregistré' => [false, RepresentativePresenceRecord::ABSENT];
        yield 'aucune réponse' => [null, RepresentativePresenceRecord::NOT_RECORDED];
    }

    #[DataProvider('cases')]
    public function test_from_recorded(?bool $present, RepresentativePresenceRecord $expected): void
    {
        self::assertSame($expected, RepresentativePresenceRecord::fromRecorded($present));
    }
}
