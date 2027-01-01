<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\OffenePruefung;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Kalendertag;
use App\Service\Postfach\Postfachhinterlegung;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Wählt aus, was die Tagesmail zum automatischen Bewerben meldet (Konzept § 4.8, § 4.12, #305), nur bei Konten, die
 * dafür freigegeben sind:
 * - **verschickt:** jede Mail, die im Zeitraum rausging (VerschickteMail), auch im Probelauf, dann so gekennzeichnet;
 * - **neu wartend:** Bewerbungen, die im Zeitraum zu wartenden wurden, nur an Treffern bei „Neu“ oder „Gemerkt“,
 *   dieselben wie unter „Wartet auf dich“ (Zustand „wartet“ mit ihren Gründen, eine gescheiterte Vorbereitung und eine
 *   versandfertige oder, bei Versand „Echt“, im Probelauf verschickte ohne Bewerbungsadresse; wann sie zu warten
 *   begann, sagt wartetSeit()); wird eine Bewerbung nach erneutem Vorbereiten wieder zu einer wartenden, steht sie
 *   wieder darin; dazu einmal eine, deren Prüfung bei „Claude-Abo“ seit 4 Stunden offen ist (#368, OffenePruefung),
 *   zum Zeitpunkt 4 Stunden nach Beginn des Wartens;
 * - **pausiert:** bei eingeschaltetem Versand, wenn das Postfach die Anmeldung abgelehnt hat oder fehlt.
 *
 * Der Zeitraum geht vom Beginn (ausschließlich) bis zum Ende (einschließlich). So steht jede Bewerbung genau in einer
 * Tagesmail, wenn der Durchlauf als Beginn das Ende des letzten Durchlaufs nimmt. Ändert nichts in der Datenbank.
 */
final readonly class Tagesmailbewerbungsauswahl
{
    public const string GESCHEITERT = 'Vorbereitung nicht fertig geworden; beim Treffer erneut anstoßen';

    public function __construct(
        private AutomatischeBewerbungRepository $bewerbungen,
        private Postfachhinterlegung $postfaecher,
        private Bewerbungsadressen $adressen,
        private ApiKeyVerschluesselung $verschluesselung,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
    ) {
    }

    /**
     * null = das Konto ist für das automatische Bewerben nicht freigegeben.
     */
    public function fuer(Jobsuchender $jobsuchender, \DateTimeImmutable $seit, \DateTimeImmutable $bis): ?Tagesmailbewerbungen
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            return null;
        }

        $zone = new \DateTimeZone(Kalendertag::ZEITZONE);
        $imZeitraum = static fn (\DateTimeImmutable $am): bool => $am > $seit && $am <= $bis;

        $verschickt = [];
        $wartend = [];
        foreach ($this->bewerbungen->vonKonto($jobsuchender) as $bewerbung) {
            $sichtung = $bewerbung->getSichtung();
            $ansicht = $sichtung->getStellenansicht();
            $link = $this->link('treffer_detail', ['id' => $sichtung->getId()]);

            foreach ($bewerbung->getVerschickteMails() as $mail) {
                if (!$imZeitraum($mail->getVerschicktAm())) {
                    continue;
                }
                $fundort = $this->fundort($sichtung, $mail->getEmpfaenger());
                $verschickt[] = [$mail->getVerschicktAm(), new Tagesmailbewerbung(
                    (int) $sichtung->getId(),
                    $ansicht->getTitel(),
                    $ansicht->getFirma(),
                    $link,
                    $mail->getVerschicktAm()->setTimezone($zone)->format('d.m.Y, H:i').' Uhr',
                    $mail->istProbelauf(),
                    $mail->istFreemail(),
                    fundort: $fundort,
                )];
            }

            if (!\in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true) || $sichtung->istBewerbungGestoppt()) {
                continue;
            }
            $wartet = $this->wartetSeit($bewerbung, $jobsuchender->getVersand());
            if (null === $wartet || !$imZeitraum($wartet[0])) {
                continue;
            }
            $wartend[] = [$wartet[0], new Tagesmailbewerbung(
                (int) $sichtung->getId(),
                $ansicht->getTitel(),
                $ansicht->getFirma(),
                $link,
                gruende: $wartet[1],
            )];
        }

        $pausiert = null;
        $pauseNeu = false;
        if ($jobsuchender->getVersand()->istEingeschaltet()) {
            $postfach = $this->postfaecher->von($jobsuchender);
            $abgelehntSeit = $postfach?->getAnmeldungAbgelehntSeit();
            if (null === $postfach) {
                $pausiert = AutomatischeBewerbungVersand::HINWEIS_KEIN_POSTFACH;
            } elseif (null !== $abgelehntSeit) {
                $pausiert = AutomatischeBewerbungVersand::HINWEIS_PAUSIERT;
                $pauseNeu = $imZeitraum($abgelehntSeit);
            }
        }

        return new Tagesmailbewerbungen(
            self::sortiert($verschickt),
            self::sortiert($wartend),
            $pausiert,
            $pauseNeu,
            $this->link('bewerbungen', ['_fragment' => 'automatisch-bewerben']),
            $this->link('einstellungen', ['_fragment' => 'postfach']),
        );
    }

    /**
     * Woher die Bewerbungsadresse stammt (#327): eigene Angabe oder der Fundort der erkannten, wie sie heute am Treffer
     * gilt, aber nur, wenn das die Adresse ist, an die die Mail ging (im Probelauf: gegangen wäre); sonst null. So nennt
     * die Tagesmail nie den Fundort einer Adresse, die erst nach dem Versand galt.
     *
     * @param string $empfaenger verschlüsselt
     */
    private function fundort(Sichtung $sichtung, string $empfaenger): ?string
    {
        try {
            $empfaenger = $this->verschluesselung->entschluesseln($empfaenger);
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }
        $adresse = $this->adressen->amTreffer($sichtung);
        if ($adresse->eigeneAngabe) {
            return null !== $adresse->eigene && 0 === strcasecmp($adresse->eigene, $empfaenger) ? 'von dir eingetragen' : null;
        }
        $erkannt = $adresse->erkannt->bewerbungsadresse();
        if (null === $erkannt || 0 !== strcasecmp($erkannt->adresse, $empfaenger)) {
            return null;
        }

        return $erkannt->fundort->bezeichnung().($erkannt->vonKi ? ', von der KI gewählt' : '');
    }

    /**
     * Seit wann und warum die Bewerbung wartet; null = sie wartet nicht.
     *
     * Wartet sie, weil eine Bewerbungsadresse fehlt (versandfertig oder aus dem Probelauf ohne Adresse, oder der Versand
     * ließ sie allein deshalb warten), zählt der Zeitpunkt, ab dem die Adresse fehlte, nicht `geaendert_am`: So steht
     * eine Bewerbung, die seit der Vorbereitung keine Adresse hat, gleich in der nächsten Tagesmail, auch bei
     * ausgeschaltetem Versand, und nicht noch einmal, wenn der Versand sie später warten lässt.
     *
     * @return array{\DateTimeImmutable, list<string>}|null
     */
    private function wartetSeit(AutomatischeBewerbung $bewerbung, Versandmodus $versand): ?array
    {
        $pruefungOffen = OffenePruefung::gemeldetAb($bewerbung);
        $hinweis = OffenePruefung::hinweis($bewerbung);
        if (null !== $pruefungOffen && null !== $hinweis) {
            return [$pruefungOffen, [$hinweis]];
        }
        $zustand = $bewerbung->getZustand();
        if (AutomatischeBewerbungZustand::Gescheitert === $zustand) {
            return [$bewerbung->getGeaendertAm(), [self::GESCHEITERT]];
        }
        $ohneAdresse = [Wartegrund::KeineBewerbungsadresse->bezeichnung()];
        if (AutomatischeBewerbungZustand::Wartet === $zustand) {
            if ([Wartegrund::KeineBewerbungsadresse] !== $bewerbung->getGruende()) {
                return [$bewerbung->getGeaendertAm(), array_map(static fn (Wartegrund $grund): string => $grund->bezeichnung(), $bewerbung->getGruende())];
            }

            return [$this->ohneAdresseSeit($bewerbung) ?? $bewerbung->getGeaendertAm(), $ohneAdresse];
        }
        $versandfertig = AutomatischeBewerbungZustand::Bereit === $zustand
            || (AutomatischeBewerbungZustand::ProbelaufVerschickt === $zustand && Versandmodus::Echt === $versand);
        if (!$versandfertig || !$this->fehltAdresse($bewerbung)) {
            return null;
        }
        $seit = $this->ohneAdresseSeit($bewerbung);

        return null === $seit ? null : [$seit, $ohneAdresse];
    }

    private function fehltAdresse(AutomatischeBewerbung $bewerbung): bool
    {
        return null === $this->adressen->amTreffer($bewerbung->getSichtung())->wirksam();
    }

    /**
     * Ab wann der Bewerbung die Bewerbungsadresse fehlte: seit der Vorbereitung oder, wenn der Jobsuchende sie später
     * entfernt hat, seit dann. Ging danach noch eine Mail raus, gab es da eine Adresse, und wann sie verschwand, ist
     * unbekannt (etwa ein geänderter Anzeigentext): null, dann zählt erst, wann der Versand sie warten lässt.
     * Eine Änderung der Adresse durch den Jobsuchenden zählt nur, wenn sie jetzt fehlt (er hat sie also entfernt).
     */
    private function ohneAdresseSeit(AutomatischeBewerbung $bewerbung): ?\DateTimeImmutable
    {
        $seit = $bewerbung->getVorbereitetAm() ?? $bewerbung->getGeaendertAm();
        $geaendert = $bewerbung->getSichtung()->getBewerbungsadresseGeaendertAm();
        if (null !== $geaendert && $geaendert > $seit && $this->fehltAdresse($bewerbung)) {
            $seit = $geaendert;
        }
        foreach ($bewerbung->getVerschickteMails() as $mail) {
            if ($mail->getVerschicktAm() >= $seit) {
                return null;
            }
        }

        return $seit;
    }

    /**
     * @param list<array{\DateTimeImmutable, Tagesmailbewerbung}> $eintraege
     *
     * @return list<Tagesmailbewerbung>
     */
    private static function sortiert(array $eintraege): array
    {
        usort($eintraege, static fn (array $a, array $b): int => [$a[0], $a[1]->sichtungId] <=> [$b[0], $b[1]->sichtungId]);

        return array_map(static fn (array $eintrag): Tagesmailbewerbung => $eintrag[1], $eintraege);
    }

    /**
     * @param array<string, mixed> $parameter
     */
    private function link(string $route, array $parameter): string
    {
        return rtrim($this->basisAdresse, '/').$this->urlGenerator->generate($route, $parameter);
    }
}
