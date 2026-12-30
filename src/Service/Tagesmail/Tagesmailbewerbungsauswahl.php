<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Wartegrund;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\Llm\Kalendertag;
use App\Service\Postfach\Postfachhinterlegung;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Wählt aus, was die Tagesmail zum automatischen Bewerben meldet (Konzept § 4.8, § 4.12, #305), nur bei Konten, die
 * dafür freigegeben sind:
 * - **verschickt:** jede Mail, die im Zeitraum rausging (VerschickteMail), auch im Probelauf, dann so gekennzeichnet;
 * - **neu wartend:** Bewerbungen, die im Zeitraum zu wartenden wurden (Zustand „wartet“ mit ihren Gründen oder eine
 *   gescheiterte Vorbereitung, erkannt an `geaendert_am`), nur an Treffern bei „Neu“ oder „Interessant“ wie unter
 *   „Wartet auf dich“; wird eine Bewerbung nach erneutem Vorbereiten wieder zu einer wartenden, steht sie wieder darin;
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
                $verschickt[] = [$mail->getVerschicktAm(), new Tagesmailbewerbung(
                    (int) $sichtung->getId(),
                    $ansicht->getTitel(),
                    $ansicht->getFirma(),
                    $link,
                    $mail->getVerschicktAm()->setTimezone($zone)->format('d.m.Y, H:i').' Uhr',
                    $mail->istProbelauf(),
                    $mail->istFreemail(),
                )];
            }

            $zustand = $bewerbung->getZustand();
            if (!\in_array($zustand, [AutomatischeBewerbungZustand::Wartet, AutomatischeBewerbungZustand::Gescheitert], true)
                || !\in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true)
                || !$imZeitraum($bewerbung->getGeaendertAm())) {
                continue;
            }
            $gruende = AutomatischeBewerbungZustand::Gescheitert === $zustand
                ? [self::GESCHEITERT]
                : array_map(static fn (Wartegrund $grund): string => $grund->bezeichnung(), $bewerbung->getGruende());
            $wartend[] = [$bewerbung->getGeaendertAm(), new Tagesmailbewerbung(
                (int) $sichtung->getId(),
                $ansicht->getTitel(),
                $ansicht->getFirma(),
                $link,
                gruende: $gruende,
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
