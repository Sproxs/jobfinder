<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Message\AlertPostfachLesen;
use App\MessageHandler\AlertPostfachLesenMessageHandler;
use App\Repository\QuellenLaufRepository;
use App\Repository\UnverarbeiteteMailRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachZugang;
use App\Service\AlertMail\Mailinhalt;
use App\Service\AlertMail\NichtErkannteMails;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Konsolenbefehl `app:alert-postfach:lesen` und Message-Handler des Schedulers (#250): lesen das Alert-Postfach und
 * löschen abgelaufene nicht erkannte Mails; ohne Zugangsdaten lesen sie nichts.
 */
final class AlertPostfachLesenCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private AlertPostfachAttrappe $postfach;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-25 10:30:00'));
        $this->postfach = new AlertPostfachAttrappe();
        self::getContainer()->set(AlertPostfach::class, $this->postfach);
    }

    public function testBefehlLiestDasPostfachUndZeigtDasErgebnis(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($anna);
        $this->postfach->einliefern("X-Original-To: {$adresse}\r\nFrom: a@b.example\r\nSubject: x\r\n\r\nText");
        $this->postfach->einliefern("X-Original-To: weg@alert.example.org\r\nSubject: x\r\n\r\nText");

        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute([]));
        self::assertStringContainsString('Alert-Postfach gelesen.', $befehl->getDisplay());
        self::assertCount(1, self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll());
        self::assertSame([], $this->postfach->mails);
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertSame(2, $laeufe[0]->getAbgerufen());
        self::assertSame(1, $laeufe[0]->getUebersprungen());
    }

    public function testBefehlOhneZugangsdatenLiestNichts(): void
    {
        self::getContainer()->set(AlertPostfachZugang::class, new AlertPostfachZugang('', 993, '', '', ''));
        $this->postfach->einliefern("X-Original-To: weg@alert.example.org\r\n\r\nText");

        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute([]));
        self::assertStringContainsString('nicht eingerichtet', $befehl->getDisplay());
        self::assertCount(1, $this->postfach->mails);
        self::assertSame([], self::getContainer()->get(QuellenLaufRepository::class)->findAll());
    }

    public function testBefehlEndetMitFehlerWennDasPostfachNichtErreichbarIst(): void
    {
        $this->postfach->nichtErreichbar = true;

        $befehl = $this->befehl();

        self::assertSame(Command::FAILURE, $befehl->execute([]));
        self::assertStringContainsString('Postfach nicht erreichbar', $befehl->getDisplay());
    }

    public function testHandlerLoeschtAbgelaufeneNichtErkannteMailsAuchOhneZugangsdaten(): void
    {
        self::getContainer()->set(AlertPostfachZugang::class, new AlertPostfachZugang('', 993, '', '', ''));
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $mails = self::getContainer()->get(NichtErkannteMails::class);
        $mails->aufheben($anna, Mailinhalt::ausRoh("Subject: alt\r\n\r\nalt"), 'Grund', new \DateTimeImmutable('2026-11-25 10:29:00'));
        $mails->aufheben($anna, Mailinhalt::ausRoh("Subject: neu\r\n\r\nneu"), 'Grund', new \DateTimeImmutable('2026-11-25 10:31:00'));

        self::getContainer()->get(AlertPostfachLesenMessageHandler::class)(new AlertPostfachLesen());

        $uebrig = $mails->von($anna);
        self::assertCount(1, $uebrig);
        self::assertSame('neu', $uebrig[0]->betreff);
        self::assertCount(1, self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll());
    }

    private function befehl(): CommandTester
    {
        $kernel = self::$kernel;
        \assert(null !== $kernel);

        return new CommandTester((new Application($kernel))->find('app:alert-postfach:lesen'));
    }
}
