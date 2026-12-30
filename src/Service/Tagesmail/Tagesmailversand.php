<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Jobsuchender;
use App\Message\TagesmailSenden;
use App\Repository\JobsuchenderRepository;
use App\Repository\SichtungRepository;
use App\Service\Konto\Mailversand;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Der regelmäßige Versand der Tagesmail (Konzept § 4.8, #260).
 *
 * Stündlich plant faelligeEinplanen() je fälligem Konto einen Durchlauf ein (Tagesmailtermin mit der Stunde und den
 * Wochentagen des Kontos, #261) und stellt dafür eine eigene Message ein; mit dem Einplanen gilt der Tag als bearbeitet, auch wenn der Versand später scheitert. Der
 * Durchlauf (durchlaufen()) wählt mit dem Mindest-Score des Kontos die Treffer seit dem letzten Einschalten, die noch
 * nicht geprüft sind, schickt die
 * Mail, wenn es etwas zu melden gibt, und vermerkt erst danach die Treffer als geprüft und die gemeldete Funkstille
 * (#264) und den gemeldeten Ausfall der KI-Bewertung (#265); als „zuletzt geprüft“ gilt die Stichzeit des Durchlaufs, bis zu
 * der er verschickte und wartende automatische Bewerbungen gemeldet hat (#305). Scheitert der Versand, bleibt alles unvermerkt; Treffer,
 * Funkstille und der Hinweis auf den Ausfall stehen in der nächsten Mail. Bricht der Worker genau zwischen Versand und Vermerk ab,
 * kann ein Treffer deshalb ausnahmsweise doppelt kommen.
 *
 * Sind seit dem späteren von „zuletzt aktiv“ und dem Einschalten Tagesmailende::FRIST_TAGE Kalendertage vergangen
 * (#266), ist die Mail des Durchlaufs die letzte: Sie geht auch ohne Neues raus und sagt, warum sie die letzte ist;
 * erst nachdem der Mailserver sie angenommen hat, ist die Tagesmail aus. Scheitert der Versand, bleibt sie an, und der
 * nächste Durchlauf versucht es erneut.
 *
 * Keine Mail an unbestätigte und wartende Konten und an Konten in der Löschfrist; ohne eingerichteten Mailversand wird
 * nichts eingeplant und nichts als geprüft vermerkt. Adressen und Inhalte der Mail kommen nicht ins Log.
 */
final readonly class Tagesmailversand
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private JobsuchenderRepository $jobsuchende,
        private SichtungRepository $sichtungen,
        private Tagesmailauswahl $auswahl,
        private Tagesmail $tagesmail,
        private Mailversand $mailversand,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Plant für jedes heute fällige Konto einen Durchlauf ein. Einplanen und Messages gehören zu einer Transaktion.
     *
     * @return int Zahl der eingeplanten Konten
     */
    public function faelligeEinplanen(): int
    {
        if (!$this->mailversand->istEingerichtet()) {
            return 0;
        }

        $jetzt = $this->uhr->now();

        return $this->entityManager->wrapInTransaction(function () use ($jetzt): int {
            $eingeplant = 0;
            foreach ($this->jobsuchende->mitTagesmail() as $jobsuchender) {
                $termin = Tagesmailtermin::fuer($jetzt, $jobsuchender->getTagesmailStunde(), $jobsuchender->getTagesmailWochentage());
                if (!$termin->istFaellig($jobsuchender->getTagesmailEingeschaltetAm(), $jobsuchender->getTagesmailEingeplantAm(), $jetzt)) {
                    continue;
                }
                $jobsuchender->tagesmailEinplanen($jetzt);
                $this->entityManager->flush();
                $this->bus->dispatch(new TagesmailSenden((int) $jobsuchender->getId()));
                ++$eingeplant;
            }

            return $eingeplant;
        });
    }

    /**
     * Ein Durchlauf für ein Konto. Ist die Tagesmail inzwischen aus, das Konto gelöscht, wartend oder in der
     * Löschfrist, oder fehlt der Mailversand, geschieht nichts.
     *
     * @throws TagesmailNichtVerschickt         wenn der Mailserver die Mail nicht annimmt; nichts ist vermerkt
     * @throws TagesmailVerschicktNichtVermerkt wenn nach angenommener Mail das Vermerken scheitert
     * @throws TagesmailOhneMailNichtVermerkt   wenn ohne fällige Mail das Vermerken scheitert
     */
    public function durchlaufen(int $jobsuchenderId): void
    {
        $jobsuchender = $this->jobsuchende->find($jobsuchenderId);
        $eingeschaltetAm = $jobsuchender?->getTagesmailEingeschaltetAm();
        if (null === $jobsuchender || null === $eingeschaltetAm || !$jobsuchender->istBestaetigt() || $jobsuchender->ruht() || !$this->mailversand->istEingerichtet()) {
            return;
        }

        $durchlauf = $this->auswahl->fuerDurchlauf($jobsuchender, $eingeschaltetAm, $jobsuchender->getTagesmailMindestScore());
        $letzte = Tagesmailende::istErreicht($jobsuchender->getZuletztAktiv(), $eingeschaltetAm, $this->uhr->now());
        $inhalt = $letzte ? $durchlauf->inhalt->alsLetzte() : $durchlauf->inhalt;
        $mitMail = !$inhalt->istLeer();
        $angenommenAm = null;
        if ($mitMail) {
            try {
                $this->tagesmail->senden($jobsuchender, $inhalt);
            } catch (TransportExceptionInterface $fehler) {
                throw new TagesmailNichtVerschickt($jobsuchenderId, $fehler);
            }
            $angenommenAm = $this->uhr->now();
        }

        try {
            $this->vermerken($jobsuchender, $durchlauf, $mitMail, $letzte);
        } catch (\Throwable $fehler) {
            throw null !== $angenommenAm ? new TagesmailVerschicktNichtVermerkt($jobsuchenderId, $angenommenAm, $fehler) : new TagesmailOhneMailNichtVermerkt($jobsuchenderId, $fehler);
        }
    }

    private function vermerken(Jobsuchender $jobsuchender, Tagesmaildurchlauf $durchlauf, bool $mitMail, bool $letzte): void
    {
        $jetzt = $this->uhr->now();
        $this->entityManager->wrapInTransaction(function () use ($jobsuchender, $durchlauf, $mitMail, $letzte, $jetzt): void {
            $this->sichtungen->alsFuerTagesmailGeprueftVermerken($durchlauf->zuPruefen, $jetzt);
            $this->sichtungen->funkstilleAlsGemeldetVermerken($durchlauf->inhalt->funkstilleSichtungen(), $jetzt);
            $jobsuchender->tagesmailGeprueft($jetzt, $mitMail, $durchlauf->stichzeit);
            // Hinweis auf eine ausgefallene KI-Bewertung (#265): einmal je Ausfall; wartet kein Treffer mehr so lange,
            // ist er vorbei, und ein neuer Ausfall kann wieder einen Hinweis auslösen.
            if (null !== $durchlauf->inhalt->bewertungsausfall) {
                $jobsuchender->bewertungsausfallGemeldet($jetzt);
            } elseif (!$durchlauf->bewertungsausfallBesteht) {
                $jobsuchender->bewertungsausfallVorbei();
            }
            if ($letzte) {
                $jobsuchender->tagesmailWegenNichtnutzungBeenden();
            }
            $this->entityManager->flush();
        });
    }
}
