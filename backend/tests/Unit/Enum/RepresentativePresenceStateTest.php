<?php

namespace App\Tests\Unit\Enum;

use App\Enum\RepresentativePresenceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** D-193 — NULL n'est jamais une absence ; une prestation sans question est non applicable. */
final class RepresentativePresenceStateTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'pertinente, présent' => [true, true, RepresentativePresenceState::PRESENT];
        yield 'pertinente, absent' => [true, false, RepresentativePresenceState::ABSENT];
        yield 'pertinente, non renseigné' => [true, null, RepresentativePresenceState::UNKNOWN];
        yield 'non pertinente, rien' => [false, null, RepresentativePresenceState::NOT_APPLICABLE];
        yield 'non pertinente, présent enregistré' => [false, true, RepresentativePresenceState::NOT_APPLICABLE];
        yield 'non pertinente, absent enregistré' => [false, false, RepresentativePresenceState::NOT_APPLICABLE];
    }

    #[DataProvider('cases')]
    public function test_resolve(bool $relevant, ?bool $present, RepresentativePresenceState $expected): void
    {
        self::assertSame($expected, RepresentativePresenceState::resolve($relevant, $present));
    }
}
