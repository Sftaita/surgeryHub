<?php

namespace App\Message;

/** D-194 (lot 04) — préaffectations changées par UNE opération, après commit : une seule notification par destinataire. */
final class PreassignmentNotificationMessage
{
    public const OFFERED = 'OFFERED';
    public const ANSWERED = 'ANSWERED';
    public const NO_REPLY = 'NO_REPLY';
    public const RELEASED_UNRESERVED = 'RELEASED_UNRESERVED';
    public const RESERVED_BEFORE_ANSWER = 'RESERVED_BEFORE_ANSWER';
    public const NOT_KEPT = 'NOT_KEPT';
    public const MANAGER_RELEASED = 'MANAGER_RELEASED';
    public const WITHDREW = 'WITHDREW';
    public const ENDED = 'ENDED';
    public const CONFIRMED = 'CONFIRMED';

    /** @param list<int> $preassignmentIds all of one instrumentist */
    public function __construct(
        public readonly string $event,
        public readonly array $preassignmentIds,
        public readonly ?int $actorId,
        public readonly string $operationId,
    ) {
    }
}
