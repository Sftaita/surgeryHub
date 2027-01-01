<?php

namespace App\MessageHandler;

use App\Message\PreassignmentNotificationMessage;
use App\Notification\PreassignmentNotifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PreassignmentNotificationMessageHandler
{
    public function __construct(private readonly PreassignmentNotifier $notifier)
    {
    }

    public function __invoke(PreassignmentNotificationMessage $message): void
    {
        $this->notifier->preassignment($message);
    }
}
