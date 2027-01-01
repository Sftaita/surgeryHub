<?php

namespace App\Tests\Functional;

use App\Entity\Hospital;
use App\Entity\InstrumentistRate;
use App\Entity\InstrumentistStatement;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\InstrumentistRateType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\EventListener\OutboundNotificationEmailFailureListener;
use App\Message\SendTemplatedEmailMessage;
use App\MessageHandler\SendTemplatedEmailMessageHandler;
use App\Service\FinancialCalculationService;
use App\Service\InstrumentistStatementService;
use App\Tests\Support\DeclaresActualHours;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * BL-130 — le parcours entier d'un décompte envoyé par e-mail : gabarit, PDF, destinataire, montant,
 * période, statut, échec SMTP, renvoi et absence de double envoi.
 */
final class InstrumentistStatementDeliveryTest extends WebTestCase
{
    use DeclaresActualHours;

    private const PASSWORD = 'Decompte130!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $token;
    private User $manager;
    private User $instrumentist;
    private InstrumentistStatement $statement;
    /** @var list<object> */
    private array $fixtures = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->manager = $this->user('ROLE_MANAGER');
        $this->instrumentist = $this->user('ROLE_INSTRUMENTIST');
        $surgeon = $this->user('ROLE_SURGEON');

        $rate = (new InstrumentistRate())->setInstrumentist($this->instrumentist)->setRateType(InstrumentistRateType::HOURLY_RATE)
            ->setAmount('725.25')->setCurrency('EUR')->setValidFrom(new \DateTimeImmutable('2020-01-01'));
        $site = (new Hospital())->setName('BL130-' . bin2hex(random_bytes(3)));
        $start = new \DateTimeImmutable('2026-06-15 08:00:00');
        $mission = (new Mission())->setType(MissionType::BLOCK)->setSite($site)->setSurgeon($surgeon)->setCreatedBy($surgeon)
            ->setStartAt($start)->setEndAt($start->modify('+2 hours'))->setStatus(MissionStatus::VALIDATED)->setInstrumentist($this->instrumentist);
        foreach ([$rate, $site, $mission] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $this->declareActualHours($mission);

        $calculations = static::getContainer()->get(FinancialCalculationService::class);
        $calculation = $calculations->approve($calculations->calculate($mission, $this->manager), $this->manager);
        $this->statement = static::getContainer()->get(InstrumentistStatementService::class)
            ->createFromEligibleLines($this->instrumentist, 'EUR', 2026, 6, [$calculation->getLines()->first()->getId()], $this->manager);
        $this->fixtures = [$rate, $site, $mission, $calculation];

        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $this->manager->getEmail(), 'password' => self::PASSWORD]));
        $this->token = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
        $this->transport()->reset();
    }

    protected function tearDown(): void
    {
        $c = $this->em->getConnection();
        $statement = (int) $this->statement->getId();
        $users = implode(',', array_map('intval', $this->userIds));
        [, $site, $mission, $calculation] = $this->fixtures;
        $c->executeStatement('SET foreign_key_checks = 0');
        $deliveries = "SELECT id FROM outbound_notification WHERE JSON_EXTRACT(payload, '$.statementId') = $statement";
        foreach ([
            "DELETE FROM outbound_notification_attempt WHERE notification_id IN ($deliveries)",
            "DELETE FROM outbound_notification WHERE JSON_EXTRACT(payload, '$.statementId') = $statement",
            "DELETE FROM generated_document WHERE source_key = 'instrumentist_statement:$statement'",
            "DELETE FROM instrumentist_statement_line WHERE statement_id = $statement",
            "DELETE FROM instrumentist_statement WHERE id = $statement",
            "DELETE FROM financial_calculation_line WHERE financial_calculation_id = " . (int) $calculation->getId(),
            "DELETE FROM financial_calculation WHERE id = " . (int) $calculation->getId(),
            "DELETE FROM instrumentist_rate WHERE instrumentist_id IN ($users)",
            "DELETE FROM mission_execution WHERE mission_id = " . (int) $mission->getId(),
            "DELETE FROM audit_event WHERE actor_id IN ($users)",
            "DELETE FROM mission WHERE id = " . (int) $mission->getId(),
            "DELETE FROM hospital WHERE id = " . (int) $site->getId(),
            "DELETE FROM user WHERE id IN ($users)",
        ] as $sql) { $c->executeStatement($sql); }
        $c->executeStatement('SET foreign_key_checks = 1');
        parent::tearDown();
    }

    public function test_statement_is_sent_once_with_its_pdf_amount_and_period(): void
    {
        $detail = $this->post('send', 200);
        self::assertSame('SENT', $detail['status']);
        self::assertSame('QUEUED', $detail['emailDelivery']['status']);

        $messages = $this->messages();
        self::assertCount(1, $messages);
        $this->work($messages[0]);

        $email = self::getMailerMessage();
        self::assertSame([$this->instrumentist->getEmail()], array_map(static fn ($a) => $a->getAddress(), $email->getTo()));
        self::assertSame([], $email->getCc());
        self::assertStringContainsString('06/2026', (string) $email->getSubject());
        self::assertStringContainsString('<strong>06/2026</strong>', (string) $email->getHtmlBody());
        self::assertStringContainsString('1 450,50 €', (string) $email->getHtmlBody());
        self::assertStringContainsString('<strong>Lignes :</strong> 1', (string) $email->getHtmlBody());
        self::assertCount(1, $email->getAttachments());
        self::assertSame('decompte-06-2026.pdf', $email->getAttachments()[0]->getFilename());
        self::assertStringStartsWith('%PDF-', $email->getAttachments()[0]->getBody());

        $delivery = $this->detail()['emailDelivery'];
        self::assertSame('SENT', $delivery['status']);
        self::assertSame($this->instrumentist->getEmail(), $delivery['recipient']);
        self::assertNotNull($delivery['sentAt']);

        // Second clic, ou second manager : refusé, aucun nouvel e-mail.
        $this->post('send', 409);
        self::assertCount(1, $this->messages());
    }

    public function test_smtp_failure_is_visible_and_the_statement_can_be_sent_again(): void
    {
        $this->post('send', 200);
        $message = $this->messages()[0];

        // Échec provisoire : Messenger va réessayer, rien n'est annoncé comme perdu, aucun renvoi possible.
        $this->smtpFails($message, willRetry: true);
        self::assertSame('QUEUED', $this->detail()['emailDelivery']['status']);
        self::assertStringContainsString('déjà en cours', $this->post('resend', 409)['error']['message']);

        $this->smtpFails($message, willRetry: false);
        $detail = $this->detail();
        self::assertSame('SENT', $detail['status'], 'émis : l\'échec de l\'e-mail n\'annule pas le document');
        self::assertSame('FAILED', $detail['emailDelivery']['status']);
        self::assertStringContainsString('connexion au serveur', $detail['emailDelivery']['failureReason']);

        $this->post('resend', 200);
        self::assertSame('QUEUED', $this->detail()['emailDelivery']['status']);
        $this->post('resend', 409);
        $messages = $this->messages();
        self::assertCount(2, $messages, 'un seul renvoi malgré deux demandes');
        self::assertSame($messages[0]->documents, $messages[1]->documents, 'le même PDF');
        $this->work($messages[1]);
        self::assertSame('SENT', $this->detail()['emailDelivery']['status']);
    }

    public function test_a_send_that_cannot_be_prepared_leaves_the_statement_ready_to_be_sent(): void
    {
        $pdf = $this->createMock(\App\Service\PdfService::class);
        $pdf->method('generateFromTemplate')->willThrowException(new \RuntimeException('PDF'));
        $c = static::getContainer();
        $mailer = new \App\Service\BillingDocumentMailer($this->em, $c->get(\App\Notification\TransactionalEmailSender::class),
            $c->get(\App\Notification\DocumentStore::class), $pdf, $c->get(\App\Activity\ActivityJournal::class), $c->get('twig'));
        $delivery = new \App\Service\InstrumentistStatementDelivery($this->em, $c->get(InstrumentistStatementService::class), $mailer);
        try {
            $delivery->send($this->statement, 'x@surgicalhub.test', $this->manager);
            self::fail('une erreur était attendue');
        } catch (\RuntimeException $e) {
            self::assertSame('PDF', $e->getMessage());
        }
        $row = $this->em->getConnection()->fetchAssociative('SELECT status, sent_at FROM instrumentist_statement WHERE id = ?', [$this->statement->getId()]);
        self::assertSame(['status' => 'GENERATED', 'sent_at' => null], $row);
        self::assertCount(0, $this->messages());
    }

    public function test_recipient_and_permissions(): void
    {
        $this->post('send', 422, ['emailTo' => 'pas-une-adresse']);
        $this->post('resend', 409);
        self::assertSame('GENERATED', $this->detail()['status']);
        self::assertNull($this->detail()['emailDelivery']);

        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $this->instrumentist->getEmail(), 'password' => self::PASSWORD]));
        $this->token = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
        $this->post('send', 403);
        self::assertCount(0, $this->messages());
    }

    // ── Outils ────────────────────────────────────────────────────────────

    /** @var list<Envelope> */
    private array $sent = [];
    /** @var list<int> */
    private array $userIds = [];

    private function user(string $role): User
    {
        $u = (new User())->setEmail('bl130-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true);
        $u->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->userIds[] = (int) $u->getId();

        return $u;
    }

    /** @return array<string, mixed> */
    private function post(string $action, int $expected, array $body = []): array
    {
        return $this->request('POST', "/$action", $expected, $body);
    }

    /** @return array<string, mixed> */
    private function detail(): array
    {
        return $this->request('GET', '', 200);
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $suffix, int $expected, array $body = []): array
    {
        $this->client->request($method, '/api/instrumentist-statements/' . $this->statement->getId() . $suffix,
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/json'], content: json_encode((object) $body));
        // Le transport en mémoire se vide à la requête suivante : on garde chaque message.
        array_push($this->sent, ...$this->transport()->getSent());
        self::assertSame($expected, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function transport(): \Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport
    {
        return static::getContainer()->get('messenger.transport.async');
    }

    /** @return list<SendTemplatedEmailMessage> les messages tels que le worker les relit, après sérialisation */
    private function messages(): array
    {
        $serializer = new PhpSerializer();
        $all = array_map(static fn (Envelope $e) => $serializer->decode($serializer->encode($e))->getMessage(), $this->sent);

        return array_values(array_filter($all, static fn ($m) => $m instanceof SendTemplatedEmailMessage && str_contains($m->htmlTemplate, 'instrumentist_statement')));
    }

    private function work(SendTemplatedEmailMessage $message): void
    {
        static::getContainer()->get(SendTemplatedEmailMessageHandler::class)($message);
    }

    private function smtpFails(SendTemplatedEmailMessage $message, bool $willRetry): void
    {
        $event = new WorkerMessageFailedEvent(new Envelope($message, [new RedeliveryStamp(0)]), 'async', new TransportException('Connection could not be established with host'));
        if ($willRetry) { $event->setForRetry(); }
        static::getContainer()->get(OutboundNotificationEmailFailureListener::class)($event);
    }
}
