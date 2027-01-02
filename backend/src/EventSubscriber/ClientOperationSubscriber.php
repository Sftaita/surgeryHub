<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Operation\ClientOperationStore;
use App\Service\Operation\OperationIdReusedException;
use App\Service\Operation\PendingOperationsException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * BL-142 (phase B) — une saisie renvoyée après une coupure n'est enregistrée qu'une fois.
 *
 * - `X-Operation-Id` (UUID) : déjà appliquée → réponse `200 {replayed: true, id}`, sans rien réexécuter. Le contrôle est refait
 *   sur une réponse d'erreur : deux envois simultanés de la même saisie donnent deux succès, jamais un faux conflit.
 * - `X-Required-Operations` (UUID séparés par des virgules) : refus si le serveur n'a pas reçu l'une d'elles (soumission).
 *
 * Ne concerne que les écritures sur une mission (`missionId` dans la route), une fois la personne authentifiée.
 */
final class ClientOperationSubscriber implements EventSubscriberInterface
{
    public const HEADER = 'X-Operation-Id';
    public const REQUIRED_HEADER = 'X-Required-Operations';
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    private const MAX_REQUIRED = 200;

    public function __construct(private readonly ClientOperationStore $operations, private readonly Security $security) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onController',
            KernelEvents::RESPONSE => ['onResponse', 10],
            KernelEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        // La soumission historique nomme ce paramètre « id ».
        $missionId = (int) ($request->attributes->get('missionId') ?? ($request->attributes->get('_route') === 'api_missions_submit' ? $request->attributes->get('id') : 0));
        $user = $this->security->getUser();
        if (!$event->isMainRequest() || $missionId <= 0 || $request->isMethodSafe() || !$user instanceof User) {
            return;
        }
        $this->operations->reset();

        $required = self::ids((string) $request->headers->get(self::REQUIRED_HEADER, ''));
        $missing = $this->operations->missing($required, (int) $user->getId());
        if ($missing !== []) {
            throw new PendingOperationsException($missing);
        }

        $ids = self::ids((string) $request->headers->get(self::HEADER, ''));
        if ($ids === []) {
            return;
        }
        if (count($ids) > 1) {
            throw new BadRequestHttpException(self::HEADER . ' attend un seul identifiant.');
        }
        $this->operations->begin($ids[0], (int) $user->getId(), $missionId, self::fingerprint($request));
        $applied = $this->operations->applied();
        if ($applied !== null) {
            $event->setController(static fn (): JsonResponse => self::replay($applied));
            $event->stopPropagation();
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $this->operations->current() === null || $event->getResponse()->getStatusCode() < 400) {
            return;
        }
        try {
            $applied = $this->operations->applied();
        } catch (OperationIdReusedException) {
            return; // la réponse est déjà ce refus
        }
        if ($applied !== null) {
            $event->setResponse(self::replay($applied));
        }
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if ($this->operations->current() !== null) {
            $this->operations->purge();
            $this->operations->reset();
        }
    }

    /** @param array{resultId: ?int} $applied */
    private static function replay(array $applied): JsonResponse
    {
        return new JsonResponse(['replayed' => true, 'id' => $applied['resultId']]);
    }

    /** Même demande : méthode, adresse et contenu. If-Match est exclu, il ne change pas l'intention. */
    private static function fingerprint(Request $request): string
    {
        return hash('sha256', $request->getMethod() . "\n" . $request->getPathInfo() . "\n" . $request->getContent());
    }

    /** @return list<string> */
    private static function ids(string $header): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (string $v) => strtolower(trim($v)), explode(',', $header)), static fn (string $v) => $v !== '')));
        if (count($ids) > self::MAX_REQUIRED) {
            throw new BadRequestHttpException('Trop d\'identifiants d\'opération.');
        }
        foreach ($ids as $id) {
            if (preg_match(self::UUID, $id) !== 1) {
                throw new BadRequestHttpException('Identifiant d\'opération invalide (UUID attendu).');
            }
        }

        return $ids;
    }
}
