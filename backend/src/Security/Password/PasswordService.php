<?php

namespace App\Security\Password;

use App\Entity\User;
use App\Notification\EmailContent;
use App\Notification\TransactionalEmailSender;
use App\Repository\UserRepository;
use App\Security\Session\DeviceSessionService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-200 (BL-115) — forgotten password and password change.
 *
 * The link's token is signed over the account's current password hash and email: it expires after one
 * hour, and the first password change (by this link or another way) makes every link invalid. Nothing
 * is stored. Every change closes all the sessions of the account and tells the person by email.
 */
final class PasswordService
{
    public const LINK_TTL = 3600;
    public const MIN = 8;
    public const MAX = 200;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly DeviceSessionService $sessions,
        private readonly TransactionalEmailSender $emails,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
        #[Autowire('%env(string:FRONTEND_URL)%')]
        private readonly string $frontendUrl,
    ) {
    }

    /** Nothing is sent to an unknown, suspended or not yet activated account (the latter has its invitation). */
    public function sendLink(string $email): void
    {
        $user = $this->users->findOneByEmailInsensitive($email);
        if (!$user instanceof User || !self::canReset($user)) {
            return;
        }
        $expires = Clock::get()->now()->getTimestamp() + self::LINK_TTL;
        $token = sprintf('%d.%d.%s', $user->getId(), $expires, $this->signature($user, $expires));

        $this->emails->queue('PASSWORD_RESET', (string) $user->getEmail(), self::name($user), new EmailContent(
            subject: 'SurgicalHub — Choisir un nouveau mot de passe',
            htmlTemplate: 'emails/password_reset.html.twig',
            // After '#': the token never reaches a server log nor a Referer header.
            context: ['displayName' => self::name($user), 'url' => rtrim($this->frontendUrl, '/') . '/reset-password#' . $token],
        ), $user, confidential: true);
    }

    /** @return User|null the account whose password was changed, null when the link is not valid any more */
    public function reset(string $token, string $password): ?User
    {
        if (preg_match('/^(\d{1,10})\.(\d{10})\.([0-9a-f]{64})$/', $token, $m) !== 1 || (int) $m[2] <= Clock::get()->now()->getTimestamp()) {
            return null;
        }

        return $this->em->wrapInTransaction(function () use ($m, $password): ?User {
            // Row lock: two simultaneous uses of one link, only the first one succeeds.
            $user = $this->em->find(User::class, (int) $m[1], LockMode::PESSIMISTIC_WRITE);
            if (!$user instanceof User) {
                return null;
            }
            $this->em->refresh($user);
            if (!self::canReset($user) || !hash_equals($this->signature($user, (int) $m[2]), $m[3])) {
                return null;
            }
            $this->apply($user, $password, 'link');

            return $user;
        });
    }

    public function change(User $user, string $password): void
    {
        $this->em->wrapInTransaction(fn () => $this->apply($user, $password, 'profile'));
    }

    private function apply(User $user, string $password, string $how): void
    {
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->em->flush();
        $this->sessions->revokeAllForUser($user);
        $this->emails->queue('PASSWORD_CHANGED', (string) $user->getEmail(), self::name($user), new EmailContent(
            subject: 'SurgicalHub — Votre mot de passe a été modifié',
            htmlTemplate: 'emails/password_changed.html.twig',
            context: ['displayName' => self::name($user)],
        ), $user);
        $this->logger->info('Mot de passe modifié', ['event' => 'auth.password_changed', 'userId' => $user->getId(), 'how' => $how]);
    }

    private static function canReset(User $user): bool
    {
        return $user->isActive() && $user->getPassword() !== null;
    }

    private function signature(User $user, int $expires): string
    {
        return hash_hmac('sha256', implode('|', [$user->getId(), $expires, mb_strtolower((string) $user->getEmail()), $user->getPassword()]), 'password-link|' . $this->secret);
    }

    private static function name(User $user): string
    {
        return trim($user->getFirstname() . ' ' . $user->getLastname()) ?: (string) $user->getEmail();
    }
}
