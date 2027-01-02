<?php

namespace App\MessageHandler;

use App\Entity\FreeSchedulePost;
use App\Message\FreePostPublishedMessage;
use App\Notification\PreassignmentNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class FreePostPublishedMessageHandler
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly PreassignmentNotifier $notifier)
    {
    }

    public function __invoke(FreePostPublishedMessage $message): void
    {
        $post = $this->em->find(FreeSchedulePost::class, $message->freePostId);
        if ($post !== null) {
            $this->notifier->freePostPublished($post, $message->operationId);
        }
    }
}
