<?php

namespace App\EventListener;

use App\Security\Exception\AccountSuspendedException;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;

/** Login refused: a suspended account gets its own code, every other refusal stays generic. */
#[AsEventListener(event: Events::AUTHENTICATION_FAILURE)]
final class AuthenticationFailureListener
{
    public function __invoke(AuthenticationFailureEvent $event): void
    {
        if ($event->getException() instanceof AccountSuspendedException) {
            $event->setResponse(new JsonResponse(
                ['code' => AccountSuspendedException::CODE, 'message' => AccountSuspendedException::MESSAGE],
                JsonResponse::HTTP_UNAUTHORIZED,
            ));
        }
    }
}
