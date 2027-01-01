<?php

namespace App\Security\Exception;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * The identity is proven (password, Google token or access token) but the account is suspended.
 * Never thrown before the credentials are verified: a wrong password keeps the generic refusal,
 * so the message reveals nothing about an account to someone who cannot sign in to it.
 */
final class AccountSuspendedException extends CustomUserMessageAccountStatusException
{
    public const CODE = 'ACCOUNT_SUSPENDED';
    public const MESSAGE = "Votre compte est actuellement suspendu. Veuillez contacter votre administrateur pour obtenir davantage d'informations.";

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
