<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use App\Twig\AnzeigenLink;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Der Link einer Anzeige in der Oberfläche (#252): der Originallink einer Anzeige aus einer Mail nur für ihren
 * Jobsuchenden, für niemanden sonst, auch keinen Admin.
 */
final class AnzeigenLinkTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string LINK = 'https://click.stepstone.de/f/a/anonym-001~~/AAAmIhA~/anonym~~';

    private Jobsuchender $anna;
    private Anzeige $anzeige;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->anzeige = new Anzeige(new Stelle('Muster GmbH', 'PHP-Entwickler', new \DateTimeImmutable()), Anzeige::QUELLE_STEPSTONE, $this->anna->getId().':x', new \DateTimeImmutable(), $this->anna);
        $this->anzeige->originalLinkSetzen($this->verschluesseln(self::LINK));
    }

    public function testDerEmpfaengerSiehtDenOriginallink(): void
    {
        $this->anmelden($this->anna);

        self::assertSame(self::LINK, $this->link()->link($this->anzeige));
    }

    public function testAndereUndAdminsSehenIhnNicht(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->anmelden($admin);
        self::assertNull($this->link()->link($this->anzeige));

        $this->anmelden($this->jobsuchendenAnlegen('ben@example.org'));
        self::assertNull($this->link()->link($this->anzeige));
    }

    public function testOhneAnmeldungKeinLink(): void
    {
        self::assertNull($this->link()->link($this->anzeige));
    }

    public function testEinGekuerzterLinkGiltFuerAlle(): void
    {
        $anzeige = new Anzeige(new Stelle('Muster GmbH', 'PHP-Entwickler', new \DateTimeImmutable()), 'ba', '1', new \DateTimeImmutable());
        $anzeige->setUrl('https://example.org/1');

        self::assertSame('https://example.org/1', $this->link()->link($anzeige));
    }

    public function testNurHttpsWirdZumLink(): void
    {
        $this->anzeige->originalLinkSetzen($this->verschluesseln('javascript:alert(1)'));
        $this->anmelden($this->anna);

        self::assertNull($this->link()->link($this->anzeige));
    }

    public function testNurAnzeigenAusMailsTragenEinenOriginallink(): void
    {
        $anzeige = new Anzeige(new Stelle('Muster GmbH', 'PHP-Entwickler', new \DateTimeImmutable()), Anzeige::QUELLE_MANUELL, 'm', new \DateTimeImmutable(), $this->anna);

        $this->expectException(\LogicException::class);
        $anzeige->originalLinkSetzen('x');
    }

    private function anmelden(Jobsuchender $jobsuchender): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($jobsuchender, 'main', $jobsuchender->getRoles()));
    }

    private function verschluesseln(string $link): string
    {
        return self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln($link);
    }

    private function link(): AnzeigenLink
    {
        return self::getContainer()->get(AnzeigenLink::class);
    }
}
