<?php

namespace App\Message;

/** BL-115 — handled by the worker: the public answer takes the same time whether the account exists or not. */
final class PasswordLinkRequestedMessage
{
    public function __construct(public readonly string $email)
    {
    }
}
