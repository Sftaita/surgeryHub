<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** D-199 — one attempt counter. Written only by App\Security\Throttle\AuthThrottleStore, in SQL. */
#[ORM\Entity]
#[ORM\Table(name: 'auth_throttle')]
#[ORM\Index(name: 'idx_auth_throttle_last_attempt', columns: ['last_attempt_at'])]
class AuthThrottle
{
    /** "<rule>:<HMAC>" — never an email address nor an IP address. */
    #[ORM\Id]
    #[ORM\Column(length: 80)]
    public string $bucket;

    #[ORM\Column]
    public int $attempts;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $lastAttemptAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $blockedUntil = null;
}
