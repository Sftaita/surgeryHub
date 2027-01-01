<?php

namespace App\Security\Throttle;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/** D-199 — same answer whether the account exists or not. */
final class TooManyAttemptsException extends AuthenticationException
{
    public const CODE = 'TOO_MANY_ATTEMPTS';

    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Too many attempts.');
    }

    public function response(): JsonResponse
    {
        $wait = $this->retryAfter <= 60 ? sprintf('%d seconde%s', $this->retryAfter, $this->retryAfter > 1 ? 's' : '') : sprintf('%d minutes', (int) ceil($this->retryAfter / 60));

        return new JsonResponse(
            ['code' => self::CODE, 'message' => "Trop de tentatives. Réessayez dans $wait.", 'retryAfter' => $this->retryAfter],
            JsonResponse::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $this->retryAfter],
        );
    }

    public function getMessageKey(): string
    {
        return 'Too many attempts.';
    }
}
