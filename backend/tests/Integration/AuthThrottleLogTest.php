<?php

namespace App\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * BL-146 — en production, une attente ouverte par la limitation des connexions doit être écrite sans qu'une erreur la suive :
 * le gestionnaire principal (`fingers_crossed`) la jetterait.
 */
final class AuthThrottleLogTest extends TestCase
{
    public function test_the_auth_channel_is_written_immediately_in_production(): void
    {
        $handlers = Yaml::parseFile(dirname(__DIR__, 2) . '/config/packages/monolog.yaml')['when@prod']['monolog']['handlers'];

        self::assertSame(['stream', 'php://stderr', 'warning', ['auth']], [$handlers['auth']['type'], $handlers['auth']['path'], $handlers['auth']['level'], $handlers['auth']['channels']]);
        self::assertContains('!auth', $handlers['main']['channels'], 'jamais écrit deux fois');
    }
}
