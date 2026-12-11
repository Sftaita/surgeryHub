<?php

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * #110 — garde du transport de test MAILER_DSN=null://null (.env.test).
 *
 * Le transport null n'envoie rien, mais il DOIT continuer à émettre les événements du mailer :
 * c'est sur eux que reposent assertEmailCount() / getMailerMessages() (dont les
 * assertEmailCount(0) qui prouvent qu'aucun e-mail n'est parti). Si un changement de
 * configuration rendait ces assertions aveugles, elles passeraient toujours — ce test échouerait.
 */
final class TestMailerTransportGuardTest extends KernelTestCase
{
    public function test_an_email_sent_in_the_test_environment_is_recorded_with_its_recipient_and_content(): void
    {
        self::bootKernel();
        self::assertSame('null://null', $_SERVER['MAILER_DSN'] ?? $_ENV['MAILER_DSN'] ?? null, 'transport de test attendu');

        self::getContainer()->get(MailerInterface::class)->send(
            (new Email())->from('ci@surgicalhub.test')->to('destinataire@surgicalhub.test')->subject('Garde #110')->text('Contenu vérifiable'),
        );

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', 'destinataire@surgicalhub.test');
        self::assertEmailHeaderSame($email, 'Subject', 'Garde #110');
        self::assertEmailTextBodyContains($email, 'Contenu vérifiable');
    }
}
