<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Versandmodus;
use App\Entity\VerschickteMail;
use App\Entity\Wartegrund;
use App\Repository\AutomatischeBewerbungRepository;
use App\Repository\BewertungRepository;
use App\Service\Bewerbungsadresse\Adressgrund;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Originalanzeigenlink;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Kalendertag;
use App\Service\Postfach\Postfachhinterlegung;
use Psr\Clock\ClockInterface;

/**
 * Die automatischen Bewerbungen eines Kontos für die Seite „Bewerbungen“ (Konzept § 4.12, „Wartende Bewerbungen und
 * Meldung“, #304), nur für Treffer bei „Neu“ oder „Gemerkt“ (verschickte in jedem Stand); gestoppte (#344) stehen weder
 * unter „Wartet auf dich“ noch unter „Geplant“:
 *
 * - **Wartet auf dich:** wartende Bewerbungen mit ihren Gründen, gescheiterte Vorbereitungen mit Hinweis, versandfertige
 *   ohne Bewerbungsadresse (Grund „keine Bewerbungsadresse“, bevor der Versand sie erreicht) und Bewerbungen, deren
 *   Prüfung bei „Claude-Abo“ seit 4 Stunden offen ist (Hinweis „Prüfung seit … offen“, #368, OffenePruefung). Dazu, ob es „Abschicken“
 *   gibt (Bewerbungsfreigabe), und ohne Adresse einen Link zum Bewerben (Bewerbungslink aus Originalanzeige oder Webseite
 *   der Firma, sonst der Link der Anzeige), warum die Adresse fehlt, und eine allgemeine Adresse zum Übernehmen (#365).
 * - **Geplant:** in Vorbereitung, versandfertig mit Adresse, gerade im Versand und bei „Echt“ die aus dem Probelauf, die
 *   nachgeholt werden; in der Reihenfolge des Versands (Festlegung 6: Wunsch „Bewerben“ zuerst, dann Score).
 * - **Verschickt:** echt verschickte und, solange nicht „Echt“ eingeschaltet ist, die im Probelauf verschickten, neueste
 *   zuerst.
 */
final readonly class AutomatischBewerbenUebersicht
{
    public function __construct(
        private AutomatischeBewerbungRepository $bewerbungen,
        private BewertungRepository $bewertungen,
        private Bewerbungsadressen $adressen,
        private Bewerbungsfreigabe $freigabe,
        private Bewerbungsvorbereitung $vorbereitung,
        private Postfachhinterlegung $postfaecher,
        private ApiKeyVerschluesselung $verschluesselung,
        private ClockInterface $uhr,
    ) {
    }

    public function fuer(Jobsuchender $jobsuchender): AutomatischBewerbenStand
    {
        $jetzt = $this->uhr->now();
        $versand = $jobsuchender->getVersand();
        $alle = $this->bewerbungen->vonKonto($jobsuchender);
        $scores = [];
        foreach ($this->bewertungen->aktuelleVonSichtungen(array_map(static fn (AutomatischeBewerbung $b): int => (int) $b->getSichtung()->getId(), $alle)) as $sichtungId => $bewertung) {
            $scores[$sichtungId] = $bewertung->getScore();
        }

        $wartend = [];
        $geplant = [];
        $verschickt = [];
        foreach ($alle as $bewerbung) {
            $sichtung = $bewerbung->getSichtung();
            $zustand = $bewerbung->getZustand();
            if (AutomatischeBewerbungZustand::Verschickt === $zustand
                || (AutomatischeBewerbungZustand::ProbelaufVerschickt === $zustand && Versandmodus::Echt !== $versand)) {
                $verschickt[] = $this->verschickt($bewerbung);
                continue;
            }
            if (!\in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true) || $sichtung->istBewerbungGestoppt()) {
                continue;
            }
            $zeile = $this->offen($bewerbung, $jetzt);
            if (null !== $zeile) {
                if ([] !== $zeile->gruende || AutomatischeBewerbungZustand::Gescheitert === $zustand || $zeile->pruefungOffen) {
                    $wartend[] = $zeile;
                } else {
                    $geplant[] = $zeile;
                }
            }
        }

        usort($wartend, static fn (AutomatischBewerbenZeile $a, AutomatischBewerbenZeile $b): int => [$b->bewerbung->getGeaendertAm(), (int) $b->sichtung->getId()] <=> [$a->bewerbung->getGeaendertAm(), (int) $a->sichtung->getId()]);
        usort($geplant, static fn (AutomatischBewerbenZeile $a, AutomatischBewerbenZeile $b): int => [$b->sichtung->istBewerbenGewuenscht(), $scores[(int) $b->sichtung->getId()] ?? -1, (int) $a->sichtung->getId()]
            <=> [$a->sichtung->istBewerbenGewuenscht(), $scores[(int) $a->sichtung->getId()] ?? -1, (int) $b->sichtung->getId()]);
        usort($verschickt, static fn (AutomatischBewerbenZeile $a, AutomatischBewerbenZeile $b): int => [$b->verschicktAm, (int) $b->sichtung->getId()] <=> [$a->verschicktAm, (int) $a->sichtung->getId()]);

        $heuteVerschickt = $versand->istEingeschaltet() ? $this->bewerbungen->vermerkteSeit($jobsuchender, Kalendertag::beginn($jetzt), Versandmodus::Probelauf === $versand) : 0;
        $tagesgrenzeErreicht = $versand->istEingeschaltet() && $heuteVerschickt >= $jobsuchender->getBewerbungTagesgrenze();

        return new AutomatischBewerbenStand(
            $versand,
            $jobsuchender->getBewerbungSchwelle(),
            $jobsuchender->getBewerbungTagesgrenze(),
            $heuteVerschickt,
            Versandzeit::erlaubt($jetzt),
            Versandzeit::naechsterBeginn($jetzt),
            $versand->istEingeschaltet() ? $this->vorbereitung->kontoSperrgrund($jobsuchender) : null,
            $this->postfaecher->von($jobsuchender),
            $wartend,
            $geplant,
            $verschickt,
            null === $jobsuchender->getTagesmailEingeschaltetAm(),
            $versand->istEingeschaltet() && !$tagesgrenzeErreicht && [] !== $geplant ? self::naechsteMailAb($jobsuchender, $jetzt) : null,
            $tagesgrenzeErreicht,
            Versandzeit::naechsterBeginn(Kalendertag::beginn($jetzt)->modify('+1 day')),
        );
    }

    /**
     * Ab wann heute die nächste Mail ohne eigenes Zutun frühestens rausgeht (#333): der heutige Beginn, wenn er noch
     * kommt, sonst der Abstand nach der vorigen; null, wenn das schon vorbei ist, gerade keine Versandzeit ist oder für
     * heute noch kein Beginn feststeht. Nur gefragt, wenn eine Bewerbung geplant und die Tagesgrenze nicht erreicht ist.
     */
    private static function naechsteMailAb(Jobsuchender $jobsuchender, \DateTimeImmutable $jetzt): ?\DateTimeImmutable
    {
        if (!Versandzeit::erlaubt($jetzt) || Versandabstand::beginnFehlt($jobsuchender, $jetzt)) {
            return null;
        }
        $ab = max($jobsuchender->getVersandbeginn(), $jobsuchender->getNaechsterVersandAb());

        return null !== $ab && $ab > $jetzt && Versandzeit::erlaubt($ab) ? $ab : null;
    }

    private function offen(AutomatischeBewerbung $bewerbung, \DateTimeImmutable $jetzt): ?AutomatischBewerbenZeile
    {
        $sichtung = $bewerbung->getSichtung();
        $adresse = $this->adressen->amTreffer($sichtung);
        // Wie beim Versand: Ohne eigene Angabe gilt keine Adresse, solange die KI den Anzeigentext noch lesen wird (#326, F1)
        $empfaenger = !$adresse->eigeneAngabe && $this->adressen->textlesungStehtAus($sichtung) ? null : $adresse->wirksam();
        $freemail = null !== $empfaenger && Bewerbungsadresssuche::istFreemail($empfaenger);
        $link = $adresse->bewerbungslink() ?? Originalanzeigenlink::fuer($sichtung->getStellenansicht())?->url;
        $webseite = null === $empfaenger ? null : $adresse->webseitenfund();
        $webseiteAm = null === $webseite ? null : $adresse->webseite?->abgerufenAm;
        // Ohne Adresse: warum, und eine allgemeine Adresse zum Übernehmen (#365, Regeln 1 und 2)
        $adressgrund = null === $empfaenger
            ? $adresse->grundOhneAdresse($sichtung->getStellenansicht()->istAusgeschrieben()) ?? ($adresse->textlesungStehtAus ? Adressgrund::SucheLaeuft : null)
            : null;
        $allgemein = null === $empfaenger ? ($adresse->allgemeineAdressen()[0] ?? null) : null;
        $zeile = static fn (?Wartegrund $grund, ?string $stand = null, bool $pruefungOffen = false): AutomatischBewerbenZeile => new AutomatischBewerbenZeile(
            $sichtung,
            $sichtung->getStellenansicht(),
            $bewerbung,
            null === $grund ? [] : [$grund],
            $stand,
            $empfaenger,
            $freemail,
            false,
            null === $empfaenger,
            null === $empfaenger ? $link : null,
            webseite: $webseite,
            webseiteAm: $webseiteAm,
            pruefungOffen: $pruefungOffen,
            adressgrund: $adressgrund,
            allgemeineAdresse: $allgemein,
            erneutSuchen: null === $empfaenger && $adresse->erneutSuchen,
            wirdErneutGesucht: null === $empfaenger && $adresse->wirdErneutGesucht,
        );

        if (OffenePruefung::gemeldet($bewerbung, $jetzt)) {
            return $zeile(null, OffenePruefung::hinweis($bewerbung), true);
        }

        return match ($bewerbung->getZustand()) {
            AutomatischeBewerbungZustand::Wartet => new AutomatischBewerbenZeile(
                $sichtung,
                $sichtung->getStellenansicht(),
                $bewerbung,
                $bewerbung->getGruende(),
                null,
                $empfaenger,
                $freemail,
                null === $this->freigabe->sperrgrund($bewerbung),
                null === $empfaenger,
                null === $empfaenger ? $link : null,
                webseite: $webseite,
                webseiteAm: $webseiteAm,
                adressgrund: $adressgrund,
                allgemeineAdresse: $allgemein,
                erneutSuchen: null === $empfaenger && $adresse->erneutSuchen,
                wirdErneutGesucht: null === $empfaenger && $adresse->wirdErneutGesucht,
            ),
            AutomatischeBewerbungZustand::Gescheitert => $zeile(null, 'Vorbereitung nicht fertig geworden: '.$bewerbung->getHinweis()),
            AutomatischeBewerbungZustand::WirdVorbereitet => $zeile(null, $bewerbung->wartetAufAbo()
                ? 'wird vorbereitet, wartet auf dein Claude-Abo'
                : ($bewerbung->laeuft($jetzt) ? 'wird vorbereitet' : ($bewerbung->getHinweis() ?? 'Vorbereitung liegengeblieben; beim Treffer fortsetzen'))),
            AutomatischeBewerbungZustand::Bereit => null === $empfaenger
                ? $zeile(Wartegrund::KeineBewerbungsadresse)
                : $zeile(null, $bewerbung->getHinweis() ?? 'geprüft und versandfertig'),
            AutomatischeBewerbungZustand::WirdVerschickt => $zeile(null, 'wird gerade verschickt'),
            AutomatischeBewerbungZustand::ProbelaufVerschickt => null === $empfaenger
                ? $zeile(Wartegrund::KeineBewerbungsadresse)
                : $zeile(null, 'aus dem Probelauf, wird an die Firma nachgeholt'),
            AutomatischeBewerbungZustand::Verschickt => null,
        };
    }

    private function verschickt(AutomatischeBewerbung $bewerbung): AutomatischBewerbenZeile
    {
        $mails = $bewerbung->getVerschickteMails();
        $letzte = [] === $mails ? null : $mails[\count($mails) - 1];
        $sichtung = $bewerbung->getSichtung();
        $empfaenger = $this->empfaenger($letzte);
        // Fundort wie heute an der Anzeige: nur, wenn die Mail an die Adresse von der Webseite ging (#327)
        $adresse = $this->adressen->amTreffer($sichtung);
        $webseite = null !== $empfaenger && $adresse->wirksam() === $empfaenger ? $adresse->webseitenfund() : null;

        return new AutomatischBewerbenZeile(
            $sichtung,
            $sichtung->getStellenansicht(),
            $bewerbung,
            empfaenger: $empfaenger,
            freemail: $letzte?->istFreemail() ?? false,
            verschicktAm: $letzte?->getVerschicktAm() ?? $bewerbung->getVersandVermerktAm(),
            probelauf: AutomatischeBewerbungZustand::ProbelaufVerschickt === $bewerbung->getZustand(),
            webseite: $webseite,
            webseiteAm: null === $webseite ? null : $adresse->webseite?->abgerufenAm,
        );
    }

    private function empfaenger(?VerschickteMail $mail): ?string
    {
        if (null === $mail) {
            return null;
        }
        try {
            return $this->verschluesselung->entschluesseln($mail->getEmpfaenger());
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }
    }
}
