<?php

namespace App\Service;

use App\Entity\InstrumentistStatement;
use App\Entity\OutboundNotification;
use App\Entity\User;
use App\Enum\InvoiceStatus;
use App\Enum\OutboundNotificationStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * BL-130 — sending a statement by email, all or nothing: under a lock on the statement, the PDF,
 * the rendered email, the status and the queued delivery are committed together. A failure leaves
 * the statement GENERATED, ready to be sent again; two simultaneous sends queue one email.
 *
 * SENT means "issued" (D-075), not "received": the fate of the email itself is lastDelivery().
 */
final class InstrumentistStatementDelivery
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InstrumentistStatementService $statements,
        private readonly BillingDocumentMailer $mailer,
    ) {
    }

    /** @throws \DomainException when the statement was already sent */
    public function send(InstrumentistStatement $statement, string $emailTo, User $actor): void
    {
        $this->em->getConnection()->transactional(function () use ($statement, $emailTo, $actor): void {
            $this->em->refresh($statement, LockMode::PESSIMISTIC_WRITE);
            $this->statements->markSent($statement, $actor);
            $this->mailer->sendStatementEmail($statement, $emailTo, $actor);
        });
    }

    /** @throws \DomainException when the statement was never issued, or while a delivery is still pending */
    public function resend(InstrumentistStatement $statement, string $emailTo, User $actor): void
    {
        $this->em->getConnection()->transactional(function () use ($statement, $emailTo, $actor): void {
            $this->em->refresh($statement, LockMode::PESSIMISTIC_WRITE);
            if (!in_array($statement->getStatus(), [InvoiceStatus::SENT, InvoiceStatus::PAID], true)) {
                throw new \DomainException('Seul un décompte déjà envoyé peut être renvoyé.');
            }
            if ($this->lastDelivery($statement)?->getStatus() === OutboundNotificationStatus::QUEUED) {
                throw new \DomainException('Un envoi de ce décompte est déjà en cours. Attendez son résultat avant de le renvoyer.');
            }
            $this->mailer->sendStatementEmail($statement, $emailTo, $actor, resend: true);
        });
    }

    public function lastDelivery(InstrumentistStatement $statement): ?OutboundNotification
    {
        $id = $this->em->getConnection()->fetchOne(
            "SELECT id FROM outbound_notification WHERE notification_type = ? AND JSON_EXTRACT(payload, '$.statementId') = ? ORDER BY id DESC LIMIT 1",
            [BillingDocumentMailer::TYPE_STATEMENT, (int) $statement->getId()],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER],
        );

        return $id === false ? null : $this->em->find(OutboundNotification::class, (int) $id);
    }
}
