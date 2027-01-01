<?php

namespace App\MessageHandler;

use App\Message\PasswordLinkRequestedMessage;
use App\Security\Password\PasswordService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PasswordLinkRequestedMessageHandler
{
    public function __construct(private readonly PasswordService $passwords)
    {
    }

    public function __invoke(PasswordLinkRequestedMessage $message): void
    {
        $this->passwords->sendLink($message->email);
    }
}
