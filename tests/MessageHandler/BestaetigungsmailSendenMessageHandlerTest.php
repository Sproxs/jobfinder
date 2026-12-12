<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Jobsuchender;
use App\Message\BestaetigungsmailSenden;
use App\Repository\KontoLinkRepository;
use App\Service\Konto\Bestaetigung;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\After;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Mime\Email;

/**
 * Die Bestätigungsmail entsteht erst im Worker (#137): Die Message trägt nur die ID des Links. Geprüft mit dem
 * echten Worker (`messenger:consume`), auch für den Fall, dass der Versand dauerhaft scheitert.
 */
final class BestaetigungsmailSendenMessageHandlerTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    #[After]
    protected function mailerZuruecksetzen(): void
    {
        $this->mailerDsn('null://null');
    }

    /**
     * Setzt MAILER_DSN wie in .env.local; der Container liest die Variable erst, wenn der Versand gebraucht wird.
     */
    private function mailerDsn(string $dsn): void
    {
        $_ENV['MAILER_DSN'] = $dsn;
        $_SERVER['MAILER_DSN'] = $dsn;
    }

    private function linkAusstellen(): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $jobsuchender = new Jobsuchender('neu@example.org', new \DateTimeImmutable());
        $entityManager->persist($jobsuchender);
        $entityManager->flush();
        self::getContainer()->get(Bestaetigung::class)->linkAusstellen($jobsuchender, 'hash-des-passworts');

        $id = self::getContainer()->get(KontoLinkRepository::class)->findAll()[0]->getId();
        self::assertNotNull($id);

        return $id;
    }

    private function worker(KernelInterface $kernel, int $messages): void
    {
        $worker = new CommandTester((new Application($kernel))->find('messenger:consume'));
        // --no-reset: Sonst vergisst der Kernel nach jeder Message, welche Mails er verschickt hat.
        $worker->execute(['receivers' => ['async'], '--limit' => $messages, '--time-limit' => 20, '--sleep' => 0.05, '--no-reset' => true]);
    }

    private function tabelleMessages(): string
    {
        $zeilen = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAllAssociative('SELECT * FROM messenger_messages');

        return (string) json_encode($zeilen);
    }

    public function testWorkerErzeugtTokenUndVerschicktDieMail(): void
    {
        $kernel = self::bootKernel();
        $id = $this->linkAusstellen();
        $platzhalter = self::getContainer()->get(KontoLinkRepository::class)->find($id)?->getTokenHash();
        self::assertEmailCount(0);

        $this->worker($kernel, 1);

        self::assertEmailCount(1);
        self::assertQueuedEmailCount(0);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('neu@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame(1, preg_match('#/registrieren/bestaetigen/([A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer));
        $token = $treffer[1] ?? '';

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $link = self::getContainer()->get(KontoLinkRepository::class)->find($id);
        self::assertNotNull($link);
        self::assertSame(hash('sha256', $token), $link->getTokenHash());
        self::assertNotSame($platzhalter, $link->getTokenHash());
        self::assertSame('[]', $this->tabelleMessages(), 'Nach dem Versand liegt nichts mehr im Transport.');
    }

    /**
     * Scheitert der Versand auch nach drei Wiederholungen, bleibt die Message im Failure-Transport, also in der
     * Datenbank und in den Backups. Dort steht nur die ID des Links, kein Token und kein Link.
     */
    public function testNachGescheitertemVersandStehtImFailureTransportNurDieIdDesLinks(): void
    {
        // Port 1 auf dem eigenen Rechner: Die Verbindung wird sofort abgelehnt, ohne Netz.
        $this->mailerDsn('smtp://127.0.0.1:1');
        $kernel = self::bootKernel();
        $id = $this->linkAusstellen();
        $async = self::getContainer()->get('messenger.transport.async');
        $failed = self::getContainer()->get('messenger.transport.failed');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertInstanceOf(MessageCountAwareInterface::class, $failed);
        self::assertInstanceOf(ListableReceiverInterface::class, $failed);

        $this->worker($kernel, 4);

        self::assertSame(0, $async->getMessageCount());
        self::assertSame(1, $failed->getMessageCount());
        $gescheitert = [...$failed->all()][0]->getMessage();
        self::assertInstanceOf(BestaetigungsmailSenden::class, $gescheitert);
        self::assertSame($id, $gescheitert->kontoLinkId);

        // Der Hash in konto_link gehört zum Token des letzten Versuchs; das Token selbst steht nirgends.
        $tabelle = $this->tabelleMessages();
        self::assertStringNotContainsString('registrieren/bestaetigen', $tabelle);
        self::assertStringNotContainsString('SendEmailMessage', $tabelle);
        $hash = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT token_hash FROM konto_link WHERE id = ?', [$id]);
        self::assertIsString($hash);
        self::assertStringNotContainsString($hash, $tabelle);
    }
}
