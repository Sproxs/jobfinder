<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Jobsuchender;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Die Tagesmail an die Adresse des Kontos (Konzept § 4.8, #259): HTML und Textfassung mit demselben Inhalt, ohne
 * Bilder, nachgeladene Inhalte und Tracking. Der Betreff nennt nur die Zahl der Termine (#263), der Bewerbungen mit
 * Funkstille (#264), der neuen Treffer und der Treffer, die wegen einer ausgefallenen KI-Bewertung warten (#265), soweit
 * vorhanden, keine Firmen oder Titel; vorne die Zahl der verschickten und neu wartenden automatischen Bewerbungen und ob
 * ihr Versand pausiert (#305). Die letzte Tagesmail eines ungenutzten Kontos (#266) beginnt im Betreff mit
 * „letzte Tagesmail“, eine Probemail aus den Einstellungen (#267) mit „Probemail“.
 *
 * Sie endet mit den Links „Tagesmail abbestellen“ (ohne Anmeldung, TagesmailAbbestellung) und „Einstellungen“ und
 * trägt `List-Unsubscribe` und `List-Unsubscribe-Post` (RFC 8058), damit Mailprogramme „Abbestellen“ anbieten (#262).
 *
 * Verschickt wird sofort über den Mail-Transport (`MAILER_DSN`) statt über den Mailer: Der legte die Mail als
 * `SendEmailMessage` in den Transport `async` und damit in die Datenbank (wie Bestaetigungsmail).
 */
final readonly class Tagesmail
{
    public function __construct(
        private TransportInterface $versand,
        #[Autowire(env: 'MAILER_ABSENDER')]
        private string $absender,
        private TagesmailAbbestellung $abbestellung,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
    ) {
    }

    public function senden(Jobsuchender $jobsuchender, Tagesmailinhalt $inhalt): void
    {
        $this->versand->send($this->email($jobsuchender, $inhalt));
    }

    public function email(Jobsuchender $jobsuchender, Tagesmailinhalt $inhalt): TemplatedEmail
    {
        $betreff = self::betreff($inhalt);
        $abbestellLink = $this->abbestellung->link($jobsuchender);

        $email = (new TemplatedEmail())
            ->from(Address::create($this->absender))
            ->to($jobsuchender->getEmail())
            ->subject($betreff)
            ->htmlTemplate('emails/tagesmail.html.twig')
            ->textTemplate('emails/tagesmail.txt.twig')
            ->context([
                'betreff' => $betreff,
                'inhalt' => $inhalt,
                'funkstille_tage' => $jobsuchender->getFunkstilleTage(),
                'frist_tage' => Tagesmailende::FRIST_TAGE,
                'abbestell_link' => $abbestellLink,
                'einstellungen_link' => rtrim($this->basisAdresse, '/').$this->urlGenerator->generate('einstellungen', ['_fragment' => 'tagesmail']),
            ]);
        $email->getHeaders()
            ->addTextHeader('List-Unsubscribe', '<'.$abbestellLink.'>')
            ->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        return $email;
    }

    /**
     * Z. B. „Jobfinder: 2 Termine, 1 neuer Treffer“, „Jobfinder: 1 Termin“, „Jobfinder: 1 Bewerbung mit Funkstille“
     * oder „Jobfinder: 3 neue Treffer“; fällt die KI-Bewertung aus (#265), am Ende etwa „2 Treffer warten auf Bewertung“.
     * Die letzte Tagesmail (#266) heißt „Jobfinder: letzte Tagesmail“, mit Inhalt etwa „Jobfinder: letzte Tagesmail,
     * 1 neuer Treffer“. Eine Probemail (#267) beginnt mit „Probemail“ und nennt auch „keine neuen Treffer“, etwa
     * „Jobfinder: Probemail, 2 neue Treffer“ oder „Jobfinder: Probemail, keine neuen Treffer“. Vorne stehen die Zahlen zum
     * automatischen Bewerben (#305), etwa „Jobfinder: 1 Bewerbung verschickt, 2 Bewerbungen warten auf dich“, im Probelauf
     * „1 Bewerbung im Probelauf verschickt“, und ob der Versand pausiert.
     */
    public static function betreff(Tagesmailinhalt $inhalt): string
    {
        $teile = [];
        if ($inhalt->probe) {
            $teile[] = 'Probemail';
        }
        if ($inhalt->letzte) {
            $teile[] = 'letzte Tagesmail';
        }
        $bewerbungen = $inhalt->bewerbungen;
        if (null !== $bewerbungen) {
            $verschickt = $bewerbungen->anzahlVerschickt();
            if ($verschickt > 0) {
                $teile[] = 1 === $verschickt ? '1 Bewerbung verschickt' : \sprintf('%d Bewerbungen verschickt', $verschickt);
            }
            $probelauf = $bewerbungen->anzahlImProbelauf();
            if ($probelauf > 0) {
                $teile[] = 1 === $probelauf ? '1 Bewerbung im Probelauf verschickt' : \sprintf('%d Bewerbungen im Probelauf verschickt', $probelauf);
            }
            $wartend = \count($bewerbungen->wartend);
            if ($wartend > 0) {
                $teile[] = 1 === $wartend ? '1 Bewerbung wartet auf dich' : \sprintf('%d Bewerbungen warten auf dich', $wartend);
            }
            if (null !== $bewerbungen->pausiert) {
                $teile[] = 'Versand der Bewerbungen pausiert';
            }
        }
        $termine = \count($inhalt->termine);
        if ($termine > 0) {
            $teile[] = 1 === $termine ? '1 Termin' : \sprintf('%d Termine', $termine);
        }
        $funkstille = \count($inhalt->funkstille);
        if ($funkstille > 0) {
            $teile[] = 1 === $funkstille ? '1 Bewerbung mit Funkstille' : \sprintf('%d Bewerbungen mit Funkstille', $funkstille);
        }
        $treffer = $inhalt->anzahl();
        $ausfall = $inhalt->bewertungsausfall;
        if ($treffer > 0 || ([] === $teile && null === $ausfall)) {
            $teile[] = 1 === $treffer ? '1 neuer Treffer' : \sprintf('%d neue Treffer', $treffer);
        } elseif ($inhalt->probe) {
            $teile[] = 'keine neuen Treffer';
        }
        if (null !== $ausfall) {
            $teile[] = 1 === $ausfall->anzahl ? '1 Treffer wartet auf Bewertung' : \sprintf('%d Treffer warten auf Bewertung', $ausfall->anzahl);
        }

        return 'Jobfinder: '.implode(', ', $teile);
    }
}
