<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Vérification de la protection de main : échec VOLONTAIRE. PR de test, ne jamais fusionner. */
final class ProtectionMainVerificationTest extends TestCase
{
    public function test_echec_volontaire(): void
    {
        self::fail('Échec volontaire : la protection de main doit empêcher la fusion.');
    }
}
