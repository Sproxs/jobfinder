<?php

declare(strict_types=1);

namespace App\Service\Konto;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Mails zur Zulassung neuer Konten (#198, ADR 0009): an den Jobsuchenden „zugelassen“ und „abgelehnt“ (auch nach
 * Ablauf der Zulassungsfrist), an die Admins „neues Konto wartet“ und die Erinnerung an bald verfallende Konten. Sie
 * enthalten kein Token und gehen wie gewohnt über den Mailer und den Worker.
 *
 * Die Links beginnen mit `DEFAULT_URI`, nicht mit dem Host der Anfrage (wie bei den übrigen Mails).
 */
final readonly class ZulassungMail
{
    public function __construct(
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'MAILER_ABSENDER')]
        private string $absender,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
    ) {
    }

    public function zugelassen(string $email): void
    {
        $this->senden($email, 'Jobfinder: Dein Konto ist zugelassen', 'emails/konto_zugelassen.txt.twig', [
            'link' => $this->link('startseite'),
        ]);
    }

    /**
     * Fester Text ohne Begründung (Entscheidung des PO vom 14.12.2026); das Konto ist beim Versand schon gelöscht.
     */
    public function abgelehnt(string $email): void
    {
        $this->senden($email, 'Jobfinder: Dein Konto wurde nicht zugelassen', 'emails/konto_abgelehnt.txt.twig', []);
    }

    /**
     * @param list<string> $admins E-Mail-Adressen der Admins; jeder bekommt eine eigene Mail
     */
    public function neuesKontoWartet(array $admins, string $email): void
    {
        foreach ($admins as $admin) {
            $this->senden($admin, 'Jobfinder: Neues Konto wartet auf Zulassung', 'emails/konto_wartet.txt.twig', [
                'konto_email' => $email,
                'link' => $this->link('konten', '#warten-auf-zulassung'),
            ]);
        }
    }

    /**
     * @param list<string>                                          $admins E-Mail-Adressen der Admins
     * @param list<array{email: string, frist: \DateTimeImmutable}> $konten
     */
    public function kontenVerfallenBald(array $admins, array $konten): void
    {
        foreach ($admins as $admin) {
            $this->senden($admin, 'Jobfinder: Wartende Konten werden bald gelöscht', 'emails/konten_verfallen_bald.txt.twig', [
                'konten' => $konten,
                'link' => $this->link('konten', '#warten-auf-zulassung'),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $kontext
     */
    private function senden(string $an, string $betreff, string $vorlage, array $kontext): void
    {
        $this->mailer->send(
            (new TemplatedEmail())
                ->from(Address::create($this->absender))
                ->to($an)
                ->subject($betreff)
                ->textTemplate($vorlage)
                ->context($kontext),
        );
    }

    private function link(string $route, string $anker = ''): string
    {
        return rtrim($this->basisAdresse, '/').$this->urlGenerator->generate($route).$anker;
    }
}
