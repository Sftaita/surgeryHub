<?php

namespace App\Security\Throttle;

use App\Entity\User;
use App\Security\Exception\AccountSuspendedException;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/** D-199 — applies AuthThrottle to the password login (firewall "login"), before the account is even looked up. */
#[AutoconfigureTag('kernel.event_subscriber', ['dispatcher' => 'security.event_dispatcher.login'])]
final class LoginThrottleSubscriber implements EventSubscriberInterface
{
    private const COUNTED = '_auth_throttle_counted';

    public function __construct(
        private readonly AuthThrottle $throttle,
        private readonly RequestStack $requests,
        private readonly PasswordHasherFactoryInterface $hashers,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Above UserProviderListener (1024) and CheckCredentialsListener (0).
            CheckPassportEvent::class => ['onCheckPassport', 2080],
            LoginSuccessEvent::class => 'onSuccess',
            LoginFailureEvent::class => 'onFailure',
        ];
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $request = $this->requests->getMainRequest();
        $badge = $event->getPassport()->getBadge(UserBadge::class);
        if ($request === null || !$badge instanceof UserBadge) {
            return;
        }
        $body = json_decode($request->getContent(), true);
        $devices = is_array($body) && is_array($body['deviceTokens'] ?? null) ? array_values($body['deviceTokens']) : [];
        $request->attributes->set(self::COUNTED, $this->throttle->login($request, $badge->getUserIdentifier(), $devices));
    }

    public function onSuccess(LoginSuccessEvent $event): void
    {
        $this->throttle->succeed($event->getRequest()->attributes->get(self::COUNTED, []));
    }

    public function onFailure(LoginFailureEvent $event): void
    {
        $exception = $event->getException();
        if ($exception instanceof TooManyAttemptsException) {
            return;
        }
        // Suspended account: thrown only after a correct password.
        if ($exception instanceof AccountSuspendedException || $exception->getPrevious() instanceof AccountSuspendedException) {
            $this->throttle->succeed($event->getRequest()->attributes->get(self::COUNTED, []));

            return;
        }
        $this->spendSameTime($event);
    }

    /** An unknown address, or an account not activated yet, is refused without hashing anything: the faster answer would reveal it. */
    private function spendSameTime(LoginFailureEvent $event): void
    {
        $passport = $event->getPassport();
        try {
            $user = $passport?->getUser();
        } catch (\Throwable) {
            $user = null;
        }
        if ($user instanceof User && $user->getPassword() !== null) {
            return;
        }
        $this->hashers->getPasswordHasher(User::class)->hash('d199-' . bin2hex(random_bytes(8)));
    }
}
