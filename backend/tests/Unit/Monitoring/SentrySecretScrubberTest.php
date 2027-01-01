<?php

namespace App\Tests\Unit\Monitoring;

use App\Monitoring\SentryIntegrationSecretScrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\Tracing\Span;
use Symfony\Component\Yaml\Yaml;

/** BL-146 — ni mot de passe ni jeton ne quitte le serveur, par une erreur ou par une mesure de performance. */
final class SentrySecretScrubberTest extends TestCase
{
    /** @return iterable<array{string}> */
    public static function routes(): iterable
    {
        foreach (['auth/login', 'auth/password/reset', 'me/password', 'invitations/complete', 'invitations/SECRET'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('routes')]
    public function test_no_secret_leaves_with_a_measure(string $path): void
    {
        $event = Event::createTransaction();
        $url = "https://api.exemple.invalid/api/$path";
        $event->setRequest(['url' => $url, 'method' => 'POST', 'data' => ['password' => 'SECRET'], 'headers' => ['x' => ['SECRET']], 'cookies' => ['r' => 'SECRET'], 'query_string' => 'token=SECRET']);
        $event->setTransaction("POST $url");
        $event->setContext('trace', ['data' => ['http.url' => $url]]);
        $span = new Span();
        $span->setDescription("GET $url");
        $span->setData(['http.url' => $url]);
        $event->setSpans([$span]);

        $sent = (new SentryIntegrationSecretScrubber())($event);

        self::assertStringNotContainsString('SECRET', json_encode([$sent->getRequest(), $sent->getTransaction(), $sent->getContexts(), $span->getDescription(), $span->getData()], \JSON_THROW_ON_ERROR));
        self::assertSame('POST', $sent->getRequest()['method'], 'la mesure reste utile');
    }

    public function test_errors_and_measures_are_both_filtered_and_no_body_is_ever_read(): void
    {
        $options = Yaml::parseFile(dirname(__DIR__, 3) . '/config/packages/sentry.yaml')['sentry']['options'];

        self::assertSame(SentryIntegrationSecretScrubber::class, $options['before_send']);
        self::assertSame(SentryIntegrationSecretScrubber::class, $options['before_send_transaction']);
        self::assertSame('none', $options['max_request_body_size']);

        $image = (string) file_get_contents(dirname(__DIR__, 4) . '/docker/php/Dockerfile.prod');
        self::assertStringContainsString('zend.exception_ignore_args=1', $image, 'aucun argument de fonction dans une trace');
    }
}
