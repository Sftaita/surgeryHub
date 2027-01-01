<?php

namespace App\Controller;

use App\Entity\User;
use App\Message\PasswordLinkRequestedMessage;
use App\Security\Password\PasswordService;
use App\Security\Session\DeviceSessionService;
use App\Security\Throttle\AuthThrottle;
use App\Security\Throttle\TooManyAttemptsException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** D-200 (BL-115) — forgotten password (public, firewall `auth_session`) and password change (signed in). */
final class AuthPasswordController extends AbstractController
{
    public function __construct(
        private readonly PasswordService $passwords,
        private readonly AuthThrottle $throttle,
    ) {
    }

    /** Always 202, whether the account exists or not. */
    #[Route('/api/auth/password/forgot', name: 'api_auth_password_forgot', methods: ['POST'])]
    public function forgot(Request $request, MessageBusInterface $bus): JsonResponse
    {
        $email = trim(self::text($request, 'email'));
        if (mb_strlen($email) > 180 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::refused('Saisissez une adresse e-mail valide.');
        }
        try {
            if ($this->throttle->passwordLink($request, $email)) {
                $bus->dispatch(new PasswordLinkRequestedMessage($email));
            }
        } catch (TooManyAttemptsException $e) {
            return $e->response();
        }

        return new JsonResponse(['message' => 'Si un compte actif correspond à cette adresse, un e-mail vient de lui être envoyé.'], JsonResponse::HTTP_ACCEPTED);
    }

    #[Route('/api/auth/password/reset', name: 'api_auth_password_reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $password = self::text($request, 'password');
        if (mb_strlen($password) < PasswordService::MIN || mb_strlen($password) > PasswordService::MAX) {
            return self::refused(sprintf('Le mot de passe doit compter de %d à %d caractères.', PasswordService::MIN, PasswordService::MAX));
        }
        $user = $this->passwords->reset(self::text($request, 'token'), $password);
        if ($user === null) {
            try {
                $this->throttle->rejectedToken($request);
            } catch (TooManyAttemptsException $e) {
                return $e->response();
            }
            return self::refused("Ce lien n'est plus valable. Demandez-en un nouveau.");
        }
        $this->throttle->recovered($request, (string) $user->getUserIdentifier());

        return new JsonResponse(['message' => 'Mot de passe modifié.']);
    }

    /** Closes every other session; the device in use gets a new one. */
    #[Route('/api/me/password', name: 'api_me_password', methods: ['POST'])]
    public function change(Request $request, #[CurrentUser] User $user, UserPasswordHasherInterface $hasher, DeviceSessionService $sessions): JsonResponse
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');
        $password = self::text($request, 'password');
        if (mb_strlen($password) < PasswordService::MIN || mb_strlen($password) > PasswordService::MAX) {
            return self::refused(sprintf('Le mot de passe doit compter de %d à %d caractères.', PasswordService::MIN, PasswordService::MAX));
        }
        try {
            $buckets = $this->throttle->currentPassword($request, (string) $user->getUserIdentifier());
        } catch (TooManyAttemptsException $e) {
            return $e->response();
        }
        if (!$hasher->isPasswordValid($user, self::text($request, 'currentPassword'))) {
            return self::refused("Le mot de passe actuel n'est pas correct.");
        }
        $this->throttle->succeed($buckets);
        $this->passwords->change($user, $password);
        $session = $sessions->open($user, (bool) ($request->getPayload()->get('rememberMe') ?? false));

        return new JsonResponse(['token' => $sessions->accessToken($user, $session), 'refresh_token' => $session->getRefreshToken()]);
    }

    private static function refused(string $message): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => 'PASSWORD_REFUSED', 'message' => $message]], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }

    private static function text(Request $request, string $key): string
    {
        $body = json_decode($request->getContent(), true);
        $value = is_array($body) ? ($body[$key] ?? '') : '';

        return is_string($value) ? $value : '';
    }
}
