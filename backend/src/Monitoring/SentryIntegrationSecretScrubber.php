<?php

namespace App\Monitoring;

use Sentry\Event;

/**
 * D-140 — `before_send` et `before_send_transaction` Sentry : le corps d'une requête d'association MedVue contient le code
 * d'association, et les requêtes de l'API machine portent le secret MedVue dans leur en-tête.
 * Ni l'un ni l'autre ne doit quitter le serveur dans un rapport d'erreur : on retire le corps,
 * la query string et les en-têtes de la requête capturée pour ces routes uniquement.
 */
final class SentryIntegrationSecretScrubber
{
    // D-157 — idem pour /api/auth/* : mot de passe, credential Google, refresh token.
    // BL-146 — et les routes d'invitation (le jeton est dans l'adresse) et de changement de mot de passe.
    private const SENSITIVE_PATH = '#/api/(medvue-integration|integrations/medvue|auth|invitations|me/password)(/|$)#';
    private const INVITATION_TOKEN = '#(/api/invitations/)(?!complete\b)[^/?\#\s"]+#';

    public function __invoke(Event $event): ?Event
    {
        $request = $event->getRequest();
        $url = (string) ($request['url'] ?? '');

        if ($url !== '' && preg_match(self::SENSITIVE_PATH, $url) === 1) {
            unset($request['data'], $request['query_string'], $request['headers'], $request['cookies']);
            $request['url'] = self::withoutToken($url);
            $event->setRequest($request);
            $event->setTransaction(self::withoutToken((string) $event->getTransaction()));
            foreach ($event->getContexts() as $name => $context) {
                $event->setContext($name, self::clean($context));
            }
            foreach ($event->getSpans() as $span) {
                $span->setDescription(self::withoutToken((string) $span->getDescription()));
                $span->setData(self::clean($span->getData()));
            }
            $event->setBreadcrumb([]);
        }

        return $event;
    }

    private static function withoutToken(string $text): string
    {
        return (string) preg_replace(self::INVITATION_TOKEN, '$1{token}', $text);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function clean(array $data): array
    {
        array_walk_recursive($data, static function (mixed &$value): void {
            $value = is_string($value) ? self::withoutToken($value) : $value;
        });

        return $data;
    }
}
