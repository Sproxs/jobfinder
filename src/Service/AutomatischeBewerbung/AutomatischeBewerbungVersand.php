<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Repository\BewertungRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Kalendertag;
use App\Service\Mappe\QpdfGescheitert;
use App\Service\Postfach\BewerbungsadresseAbgelehnt;
use App\Service\Postfach\BewerbungsmailGescheitert;
use App\Service\Postfach\Bewerbungsmailversand;
use App\Service\Postfach\PostfachAngaben;
use App\Service\Postfach\PostfachFehlergrund;
use App\Service\Postfach\Postfachhinterlegung;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Verschickt versandfertige automatische Bewerbungen über das eigene Postfach des Jobsuchenden (Konzept § 4.12, #303).
 *
 * - **Versand** je Konto: Aus (nichts geht raus), Probelauf (an die eigene Adresse, mit dem Hinweis, an wen sie gegangen
 *   wäre; Bewerbungsstand und 90-Tage-Regel bleiben unberührt) oder Echt (an die Bewerbungsadresse, danach „Beworben“
 *   mit Verlauf). Nach dem Umschalten auf „Echt“ werden Bewerbungen aus dem Probelauf nachgeholt.
 * - **Letzte Prüfung direkt vor dem Versand** (Festlegung 5): Konto freigegeben und nicht ruhend, Versand an, Stelle noch
 *   ausgeschrieben, Stand noch „Neu“ oder „Interessant“, Versandzeit (7 bis 22 Uhr in Europe/Berlin, #304), Tagesgrenze
 *   (je Konto einstellbar, je Kalendertag in Europe/Berlin, Probelauf und echt getrennt gezählt), Postfach hinterlegt und nicht pausiert; dann wartet sie, wenn der Text nicht mehr der
 *   geprüfte ist, der Treffer keine Bewerbungsadresse hat (erkannt oder vom Jobsuchenden geändert oder eingetragen)
 *   oder sie als Empfänger ungültig ist, an dieselbe Firma in 90 Tagen schon eine Bewerbung ging (auch eine von Hand, eine gerade laufende
 *   und eine, bei der unklar ist, ob sie ankam) oder der Anhang nicht geht (Festlegung 7). Konto, Stand, Stelle,
 *   Tagesgrenze und 90-Tage-Regel prüft sie direkt vor dem Vermerk noch einmal auf gesperrt neu geladenen Daten
 *   (vermerken()), damit Umschalten oder Verwerfen mitten in einem Lauf sofort wirkt und zwei gleichzeitige Läufe
 *   nicht zweimal an dieselbe Firma schicken. Ist der geprüfte Text einer im alten Stil (prompt_version unter 4 von
 *   `prompts/bewerbung-mail.md`), geht er nicht raus, bis die einmalige Neufassung ihn neu geschrieben und geprüft hat
 *   (EinmaligeNeufassung, #341).
 * - **Vermerk vor dem Versand** (Festlegung 4): Unmittelbar vor dem Versand wird vermerkt, dass die Mail rausgeht
 *   (bedingtes UPDATE, nur aus dem erwarteten Zustand). Hat der Mailserver nichts bekommen (nicht erreichbar, Anmeldung
 *   abgelehnt), geht sie zurück. Bricht die Übergabe an den Mailserver ab, wird sie sofort einmal wiederholt (im
 *   ungünstigen Fall kommt sie doppelt an, vom PO am 30.12.2026 entschieden); scheitert auch die Wiederholung oder bricht
 *   der Lauf zwischen Vermerk und Abschluss ab, ist unklar, ob sie ankam: Sie wartet mit Hinweis und wird nicht mehr
 *   wiederholt (versandHaengtAufraeumen()).
 * - Lehnt das Postfach die Anmeldung ab, pausiert der Versand des Kontos, bis der Jobsuchende den Zugang mit einer
 *   neuen Testmail erneuert (Festlegung 10).
 *
 * - **Einzeln und zu krummen Uhrzeiten** (#333, Versandabstand): je Konto und Tag frühestens ab einem zufälligen Beginn
 *   zwischen 7:01 und 7:15 Uhr, danach jede Mail 3 bis 12 Minuten nach der vorigen; Treffer bei „Interessant“ und mit
 *   „Abschicken“ freigegebene Bewerbungen, die heute in den Versandzeiten versandfertig wurden, ohne Abstand. Der
 *   Abstand wird unter der Sperre des Vermerks geprüft und gesetzt. Muss eine Bewerbung warten, verbraucht das keinen
 *   Abstand; die nächste kommt im selben Durchgang dran.
 * - Ein unerwarteter Fehler bei einer Bewerbung beendet den Lauf nicht; die übrigen gehen weiter (Versandausgang::Fehler).
 *
 * Ins Log kommen nur IDs und Gründe, nie Adressen, Texte oder Dokumente.
 */
final readonly class AutomatischeBewerbungVersand
{
    /** Standard der Tagesgrenze; einstellbar je Konto seit #304 (Jobsuchender::getBewerbungTagesgrenze()) */
    public const int TAGESGRENZE = Jobsuchender::BEWERBUNG_TAGESGRENZE_STANDARD;

    /** An dieselbe Firma höchstens eine Bewerbung in so vielen Tagen */
    public const int TAGE_JE_FIRMA = 90;

    /** Nach so vielen Minuten gilt ein vermerkter, nicht abgeschlossener Versand als abgebrochen: unklar */
    public const int MINUTEN_BIS_UNKLAR = 15;

    /**
     * War der Mailserver nicht erreichbar, ließ sich der Anhang gerade nicht bilden oder scheiterte sie unerwartet,
     * versucht der Versand dieselbe Bewerbung frühestens nach so vielen Minuten erneut, nicht bei jeder Prüfung (#333).
     */
    public const int MINUTEN_BIS_NAECHSTER_VERSUCH = 15;

    public const string HINWEIS_PAUSIERT = 'Dein Postfach hat die Anmeldung abgelehnt; der Versand pausiert, bis du den Zugang in den Einstellungen mit einer neuen Testmail erneuerst.';
    public const string HINWEIS_NICHT_ERREICHBAR = 'Dein Mailserver war nicht erreichbar; der Jobfinder versucht es später noch einmal.';
    public const string HINWEIS_KEIN_POSTFACH = 'Für den Versand fehlt dein eigenes Postfach; hinterlege es in den Einstellungen.';

    public function __construct(
        private AutomatischeBewerbungRepository $bewerbungen,
        private AnschreibenRepository $anschreiben,
        private BewertungRepository $bewertungen,
        private Bewerbungsadressen $adressen,
        private Bewerbungsanhang $anhang,
        private Postfachhinterlegung $postfaecher,
        private Bewerbungsmailversand $mailversand,
        private ApiKeyVerschluesselung $verschluesselung,
        private Versandabstand $abstand,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Für den Befehl `app:bewerbungen:verschicken`: erst Bewerbungen, die nur auf eine Bewerbungsadresse warteten, wieder
     * versandfertig machen (adresseNachgetragen()), dann verschicken, was dran ist (verschickenWasDranIst()).
     *
     * @return array<string, int> Zahl je Versandausgang
     */
    public function offeneVerschicken(): array
    {
        $this->adresseNachgetragen();

        return $this->verschickenWasDranIst();
    }

    /**
     * Verschickt alle Bewerbungen, die gerade dran sind: Treffer bei „Interessant“ zuerst, danach nach Score
     * (Festlegung 6); außerhalb der Versandzeiten keine, vor dem Beginn des Tages keine und ohne eigenes Zutun nur eine
     * je Abstand (#333). Läuft jede Minute (Message `BewerbungenVerschicken`). Vorher werden abgebrochene Versände als
     * unklar markiert. Nachgetragene Adressen sieht diese Prüfung nicht durch; das macht der Lauf alle 15 Minuten
     * (AutomatischBewerben, adresseNachgetragen()).
     *
     * @return array<string, int> Zahl je Versandausgang
     */
    public function verschickenWasDranIst(): array
    {
        $this->versandHaengtAufraeumen();
        $zahlen = array_fill_keys(array_map(static fn (Versandausgang $ausgang): string => $ausgang->value, Versandausgang::cases()), 0);
        if (!Versandzeit::erlaubt($this->uhr->now())) {
            return $zahlen;
        }
        foreach ($this->inReihenfolge($this->bewerbungen->zumVersand()) as $bewerbung) {
            try {
                $ausgang = $this->verschicken($bewerbung);
            } catch (\Throwable $e) {
                $ausgang = Versandausgang::Fehler;
                $this->nachFehler($bewerbung, $e);
            }
            ++$zahlen[$ausgang->value];
        }

        return $zahlen;
    }

    /**
     * Ein unerwarteter Fehler bei einer Bewerbung: ins Log nur Art und Ort, nicht die Meldung (sie kann eine Adresse
     * nennen). Ungespeicherte Änderungen an ihr werden verworfen, damit sie nicht mit der nächsten Bewerbung gespeichert
     * werden. Brach es vor dem Vermerk ab, versucht es eine Prüfung frühestens nach MINUTEN_BIS_NAECHSTER_VERSUCH erneut;
     * danach wird sie unklar (versandHaengtAufraeumen()), es geht also nichts doppelt raus.
     */
    private function nachFehler(AutomatischeBewerbung $bewerbung, \Throwable $e): void
    {
        $this->logger->error('Automatische Bewerbung {bewerbung}: unerwarteter Fehler beim Versand ({fehler} in {ort}); der Lauf geht mit den übrigen weiter', [
            'bewerbung' => $bewerbung->getId(),
            'fehler' => $e::class,
            'ort' => basename($e->getFile()).':'.$e->getLine(),
        ]);
        if (!$this->entityManager->isOpen()) {
            return;
        }
        try {
            $this->entityManager->refresh($bewerbung);
            $this->entityManager->refresh($bewerbung->getSichtung());
            // Nicht bei jeder Prüfung (jede Minute) erneut scheitern und ins Log schreiben
            $bewerbung->spaeterVersuchen($this->naechsterVersuch());
            $this->entityManager->flush();
        } catch (\Throwable) {
            // Lässt sie sich nicht neu laden, bleibt es beim Eintrag im Log
        }
    }

    /**
     * Ein vermerkter Versand, der seit MINUTEN_BIS_UNKLAR nicht abgeschlossen ist, brach zwischen Vermerk und Abschluss
     * ab: Ob die Mail ankam, ist unklar. Er wartet mit Hinweis und wird nicht wiederholt (Festlegung 4).
     */
    public function versandHaengtAufraeumen(): int
    {
        $jetzt = $this->uhr->now();
        $haengend = $this->bewerbungen->versandHaengtSeit($jetzt->modify(\sprintf('-%d minutes', self::MINUTEN_BIS_UNKLAR)));
        foreach ($haengend as $bewerbung) {
            $bewerbung->versandUnklar($jetzt);
            $this->logger->warning('Automatische Bewerbung {bewerbung}: Versand brach nach dem Vermerk ab, ob die Mail ankam, ist unklar', ['bewerbung' => $bewerbung->getId()]);
        }
        $this->entityManager->flush();

        return \count($haengend);
    }

    /**
     * Bewerbungen, die nur mit dem Grund „Keine Bewerbungsadresse“ warten, deren Treffer inzwischen eine hat (erkannt
     * oder eigene Angabe), sind wieder versandfertig, ohne neues Schreiben oder Prüfen (#325); auch solche, die schon vor
     * dem Deploy so warteten. Ist der Text nicht mehr der geprüfte, wartet sie stattdessen mit „Eigenes Anschreiben“, wie
     * es die letzte Prüfung vor dem Versand ohnehin entschiede. Nur bei Konten, die verschicken (freigegeben, nicht
     * ruhend, Versand eingeschaltet), und Treffern auf „Neu“ oder „Interessant“ mit ausgeschriebener Stelle; alle übrigen
     * Prüfungen macht weiter erst der Versand (verschicken()). Bewerbungen mit anderen oder weiteren Gründen bleiben, wie
     * sie sind. Läuft alle 15 Minuten im Lauf des automatischen Bewerbens (AutomatischBewerben), rund um die Uhr, und
     * vor dem Befehl `app:bewerbungen:verschicken`, nicht bei der Prüfung jede Minute (#333).
     *
     * @return int so viele wieder versandfertig
     */
    public function adresseNachgetragen(): int
    {
        $jetzt = $this->uhr->now();
        $versandfertig = 0;
        foreach ($this->bewerbungen->wartenNurAufBewerbungsadresse() as $bewerbung) {
            $sichtung = $bewerbung->getSichtung();
            if (!self::kontoVerschickt($sichtung->getJobsuchender()) || !self::standUndStelleErlauben($sichtung)) {
                continue;
            }
            if (null === $this->bewerbungsadresse($sichtung)) {
                continue;
            }
            if (null === $this->gepruefterText($bewerbung)) {
                $bewerbung->vorDemVersandWarten(Wartegrund::EigenesAnschreiben, $jetzt);
                continue;
            }
            if (!$bewerbung->adresseNachgetragen($jetzt)) {
                continue;
            }
            ++$versandfertig;
            $this->logger->info('Automatische Bewerbung {bewerbung}: Der Treffer hat jetzt eine Bewerbungsadresse, sie ist wieder versandfertig', ['bewerbung' => $bewerbung->getId()]);
        }
        $this->entityManager->flush();

        return $versandfertig;
    }

    /**
     * Wie viele Bewerbungen aus dem Probelauf nach dem Umschalten auf „Echt“ nachgeholt würden: im Probelauf verschickt,
     * Treffer noch auf „Neu“ oder „Interessant“, die Stelle noch ausgeschrieben (Festlegung 5), nicht bearbeitet
     * (imProbelaufBearbeitete()) und nach der 90-Tage-Regel: keine an eine Firma, an die in 90 Tagen schon eine echte
     * Bewerbung ging, und je Firma höchstens eine. Tagesgrenze, Postfach und Anhang prüft erst die letzte Prüfung vor
     * dem Versand; die Tagesgrenze verteilt die Bewerbungen nur auf mehrere Tage.
     */
    public function nachzuholende(Jobsuchender $jobsuchender): int
    {
        return \count($this->firmenFuerEcht($this->offeneAusDemProbelauf($jobsuchender)));
    }

    /**
     * Wie viele versandfertige Bewerbungen nach dem Umschalten auf „Echt“ an die Firmen gingen, die mit ihrem jetzigen
     * Text noch nicht im Probelauf an die eigene Adresse gingen (etwa weil die Tagesgrenze im Probelauf erreicht war,
     * noch kein Lauf kam oder der Jobsuchende sie nach dem Probelauf neu vorbereitet hat). Gezählt
     * wie bei nachzuholende(), aber ohne die Firmen, die dort schon mitzählen: An dieselbe Firma geht nur eine.
     */
    public function versandfertigeNieImProbelauf(Jobsuchender $jobsuchender): int
    {
        $nachzuholen = $this->firmenFuerEcht($this->offeneAusDemProbelauf($jobsuchender));
        $versandfertig = $this->firmenFuerEcht(array_values(array_filter(
            $this->bewerbungen->versandfertige($jobsuchender),
            static fn (AutomatischeBewerbung $bewerbung): bool => self::standUndStelleErlauben($bewerbung->getSichtung()),
        )));

        return \count(array_diff_key($versandfertig, $nachzuholen));
    }

    /**
     * Die Firmen, an die von diesen Bewerbungen bei „Echt“ eine ginge: nicht bearbeitet und nach der 90-Tage-Regel.
     *
     * @param list<AutomatischeBewerbung> $bewerbungen
     *
     * @return array<string, true>
     */
    private function firmenFuerEcht(array $bewerbungen): array
    {
        $jetzt = $this->uhr->now();
        $firmen = [];
        foreach ($bewerbungen as $bewerbung) {
            $sichtung = $bewerbung->getSichtung();
            if ($this->bearbeitet($bewerbung) || $this->firmaSchonBeworben($sichtung, $jetzt)) {
                continue;
            }
            $firmen[$sichtung->getStellenansicht()->getFirmaNormalisiert()] = true;
        }

        return $firmen;
    }

    /**
     * Wie viele Bewerbungen aus dem Probelauf der Jobsuchende danach so bearbeitet hat, dass sie nicht von selbst
     * nachgeholt werden: Anschreiben geändert oder Bewerbungsadresse entfernt. Ein geändertes Anschreiben prüft „Erneut
     * vorbereiten“, und besteht es, wird die Bewerbung nachgeholt (Bewerbungsvorbereitung). Eine geänderte oder
     * eingetragene Bewerbungsadresse hält das Nachholen nicht auf; die Bewerbung geht dann an sie.
     */
    public function imProbelaufBearbeitete(Jobsuchender $jobsuchender): int
    {
        return \count(array_filter($this->offeneAusDemProbelauf($jobsuchender), $this->bearbeitet(...)));
    }

    /**
     * @return list<AutomatischeBewerbung>
     */
    private function offeneAusDemProbelauf(Jobsuchender $jobsuchender): array
    {
        return array_values(array_filter(
            $this->bewerbungen->imProbelaufVerschickt($jobsuchender),
            static fn (AutomatischeBewerbung $bewerbung): bool => self::standUndStelleErlauben($bewerbung->getSichtung()),
        ));
    }

    private function bearbeitet(AutomatischeBewerbung $bewerbung): bool
    {
        return null === $this->gepruefterText($bewerbung) || null === $this->bewerbungsadresse($bewerbung->getSichtung());
    }

    public function verschicken(AutomatischeBewerbung $bewerbung): Versandausgang
    {
        $sichtung = $bewerbung->getSichtung();
        $jobsuchender = $sichtung->getJobsuchender();
        $versand = $jobsuchender->getVersand();
        $zustand = $bewerbung->getZustand();
        $jetzt = $this->uhr->now();

        if (!self::kontoVerschickt($jobsuchender)) {
            return Versandausgang::Uebersprungen;
        }
        if (!(AutomatischeBewerbungZustand::Bereit === $zustand || (AutomatischeBewerbungZustand::ProbelaufVerschickt === $zustand && Versandmodus::Echt === $versand))) {
            return Versandausgang::Uebersprungen;
        }
        if (!self::standUndStelleErlauben($sichtung) || !Versandzeit::erlaubt($jetzt)) {
            return Versandausgang::Uebersprungen;
        }
        $probelauf = Versandmodus::Probelauf === $versand;
        if ($this->bewerbungen->vermerkteSeit($jobsuchender, self::tagesbeginn($jetzt), $probelauf) >= $jobsuchender->getBewerbungTagesgrenze()) {
            return Versandausgang::Uebersprungen;
        }
        $naechsterVersuch = $bewerbung->getNaechsterVersuchAb();
        if (null !== $naechsterVersuch && $jetzt < $naechsterVersuch) {
            return Versandausgang::Uebersprungen;
        }
        $postfach = $this->postfaecher->von($jobsuchender);
        if (null === $postfach) {
            return $this->hinweisen($bewerbung, self::HINWEIS_KEIN_POSTFACH);
        }
        if ($postfach->istVersandPausiert()) {
            return $this->hinweisen($bewerbung, self::HINWEIS_PAUSIERT);
        }

        $text = $this->gepruefterText($bewerbung);
        if (null === $text) {
            return $this->warten($bewerbung, Wartegrund::EigenesAnschreiben);
        }
        // Ein Mailtext im alten Stil geht nicht mehr raus; die einmalige Neufassung stößt ihn neu an (#341)
        if (EinmaligeNeufassung::alterGepruefterText($bewerbung, $this->anschreiben->vonSichtung($sichtung))) {
            return $this->hinweisen($bewerbung, EinmaligeNeufassung::HINWEIS);
        }
        $empfaenger = $this->bewerbungsadresse($sichtung);
        if (null === $empfaenger) {
            return $this->warten($bewerbung, Wartegrund::KeineBewerbungsadresse);
        }
        if (!self::istGueltigerEmpfaenger($empfaenger)) {
            return $this->warten($bewerbung, Wartegrund::BewerbungsadresseUngueltig);
        }
        if ($this->firmaSchonBeworben($sichtung, $jetzt)) {
            return $this->warten($bewerbung, Wartegrund::FirmaInNeunzigTagen);
        }
        // Beginn des Tages und Abstand (#333): erst nach den Gründen zu warten, damit eine wartende Bewerbung sofort unter
        // „Wartet auf dich“ steht und keinen Abstand verbraucht; vor dem Anhang, der Zeit kostet.
        if (Versandabstand::beginnFehlt($jobsuchender, $jetzt)) {
            $this->beginnFestlegen($jobsuchender, $jetzt);
        }
        if (!Versandabstand::darf($jobsuchender, $bewerbung, $jetzt)) {
            return Versandausgang::Uebersprungen;
        }
        try {
            $anhang = $this->anhang->bilden($sichtung);
        } catch (AnhangNichtMoeglich $e) {
            return $this->warten($bewerbung, $e->grund);
        } catch (QpdfGescheitert $e) {
            $this->logger->error('Automatische Bewerbung {bewerbung}: qpdf ist gestört, der Anhang lässt sich gerade nicht bilden. {meldung}', ['bewerbung' => $bewerbung->getId(), 'meldung' => $e->getMessage(), 'exception' => $e]);

            return $this->hinweisen($bewerbung, 'Der Anhang ließ sich gerade nicht bilden; der Jobfinder versucht es später noch einmal.', spaeterVersuchen: true);
        }

        try {
            $passwort = $this->verschluesselung->entschluesseln($postfach->getPasswortVerschluesselt());
        } catch (ApiKeyNichtEntschluesselbar) {
            return $this->hinweisen($bewerbung, 'Das App-Passwort deines Postfachs lässt sich nicht entschlüsseln; hinterlege das Postfach in den Einstellungen neu.');
        }
        $ip = $this->postfaecher->oeffentlicheIp($postfach->getServer());
        if (null === $ip) {
            return $this->hinweisen($bewerbung, self::HINWEIS_NICHT_ERREICHBAR, spaeterVersuchen: true);
        }
        $mail = $this->mail($bewerbung, $postfach, $empfaenger, $text, $anhang, $probelauf);

        // Nie doppelt: erst vermerken, dann verschicken. Gelingt der Vermerk nicht, hat ein anderer Lauf sie schon, oder
        // die letzte Prüfung auf frischen Daten lässt sie nicht mehr zu.
        $abstandVorher = null;
        if (!$this->vermerken($bewerbung, $zustand, $versand, $jetzt, $abstandVorher)) {
            return Versandausgang::Uebersprungen;
        }

        $angaben = PostfachAngaben::aus($postfach->getAdresse(), $postfach->getServer(), (string) $postfach->getPort());
        try {
            $this->mailversand->verschicken($angaben, $passwort, $ip, $mail);
        } catch (BewerbungsmailGescheitert $e) {
            if (!$e->vielleichtAngekommen) {
                $this->abstandZuruecknehmen($jobsuchender, $abstandVorher);

                return $this->gescheitert($bewerbung, $zustand, $postfach, $e);
            }
            if (!$this->einmalWiederholen($bewerbung, $angaben, $passwort, $ip, $mail, $e)) {
                return Versandausgang::Unklar;
            }
        } catch (BewerbungsadresseAbgelehnt) {
            $this->abstandZuruecknehmen($jobsuchender, $abstandVorher);
            $bewerbung->adresseAbgelehnt($zustand, $this->uhr->now());
            $this->entityManager->flush();
            $this->logger->info('Automatische Bewerbung {bewerbung}: Der Mailserver nimmt die Empfängeradresse nicht an, nichts ging raus; sie wartet', ['bewerbung' => $bewerbung->getId()]);

            return Versandausgang::Wartet;
        }

        $jetzt = $this->uhr->now();
        $bewerbung->verschickt(
            $probelauf,
            $this->verschluesselung->verschluesseln($empfaenger),
            Bewerbungsadresssuche::istFreemail($empfaenger),
            $this->verschluesselung->verschluesseln($text),
            $anhang->eintraege,
            $jetzt,
        );
        if (!$probelauf) {
            $sichtung->standWechseln(Bewerbungsstand::Beworben, $jetzt);
        }
        $this->entityManager->flush();
        $this->logger->info('Automatische Bewerbung {bewerbung} von Jobsuchendem {jobsuchender} verschickt ({versand})', [
            'bewerbung' => $bewerbung->getId(),
            'jobsuchender' => $jobsuchender->getId(),
            'versand' => $versand->value,
        ]);

        return $probelauf ? Versandausgang::ProbelaufVerschickt : Versandausgang::Verschickt;
    }

    /**
     * Letzte Prüfung und Vermerk in einer Transaktion, auf frisch geladenen Daten (Festlegung 4 und 5): Das Konto und der
     * Treffer werden gesperrt neu geladen (SELECT … FOR UPDATE), die Stelle neu gelesen. Erst dann wird geprüft, ob das
     * Konto noch verschickt, der Versand noch derselbe ist, mit dem die Mail gebaut wurde (nach einem Wechsel von „Echt“
     * auf „Probelauf“ geht also nichts mehr an eine Firma), der Stand noch „Neu“ oder „Interessant“, die Stelle noch
     * ausgeschrieben, die Tagesgrenze nicht erreicht und an dieselbe Firma in 90 Tagen noch keine Bewerbung gegangen
     * oder unterwegs ist, und dann vermerkt. Die Sperre auf dem Konto lässt einen gleichzeitigen Lauf erst zählen und
     * prüfen, wenn dieser Vermerk steht, und hält Umschalten und Verwerfen so lange an; so kommen auch zwei Läufe
     * zusammen nicht über die Tagesgrenze und schicken nicht zweimal an dieselbe Firma. Ebenso Beginn und Abstand (#333):
     * Geprüft wird auf dem gesperrten Konto, und mit dem Vermerk steht fest, ab wann die nächste Mail raus darf; zwei
     * gleichzeitige Läufe umgehen den Abstand also nicht.
     *
     * @param \DateTimeImmutable|null $abstandVorher bekommt den Abstand vor dem Vermerk, damit ein nicht begonnener
     *                                               Versand ihn zurücknehmen kann (abstandZuruecknehmen())
     */
    private function vermerken(AutomatischeBewerbung $bewerbung, AutomatischeBewerbungZustand $zustand, Versandmodus $versand, \DateTimeImmutable $jetzt, ?\DateTimeImmutable &$abstandVorher): bool
    {
        $sichtung = $bewerbung->getSichtung();
        $jobsuchender = $sichtung->getJobsuchender();
        $probelauf = Versandmodus::Probelauf === $versand;
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            $this->entityManager->refresh($jobsuchender, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($sichtung, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($sichtung->getStelle());
            $vermerkt = self::kontoVerschickt($jobsuchender)
                && $versand === $jobsuchender->getVersand()
                && self::standUndStelleErlauben($sichtung)
                && Versandzeit::erlaubt($this->uhr->now())
                && Versandabstand::darf($jobsuchender, $bewerbung, $this->uhr->now())
                && $this->bewerbungen->vermerkteSeit($jobsuchender, self::tagesbeginn($jetzt), $probelauf) < $jobsuchender->getBewerbungTagesgrenze()
                && !$this->firmaSchonBeworben($sichtung, $jetzt)
                && $this->bewerbungen->versandVermerken($bewerbung, $zustand, $probelauf, $jetzt);
            if ($vermerkt) {
                $abstandVorher = $jobsuchender->getNaechsterVersandAb();
                $this->abstand->nachVersand($jobsuchender, $this->uhr->now());
                $this->entityManager->flush();
            }
            $verbindung->commit();
        } catch (\Throwable $e) {
            $verbindung->rollBack();

            throw $e;
        }

        return $vermerkt;
    }

    /**
     * Legt den heutigen Beginn am Konto fest (#333), unter der Sperre des Kontos: Laufen zwei Prüfungen gleichzeitig,
     * würfelt nur die erste, die zweite übernimmt ihren Beginn.
     */
    private function beginnFestlegen(Jobsuchender $jobsuchender, \DateTimeImmutable $jetzt): void
    {
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            $this->entityManager->refresh($jobsuchender, LockMode::PESSIMISTIC_WRITE);
            if ($this->abstand->beginnFestlegen($jobsuchender, $jetzt)) {
                $this->entityManager->flush();
            }
            $verbindung->commit();
        } catch (\Throwable $e) {
            $verbindung->rollBack();

            throw $e;
        }
    }

    /**
     * Ging nichts raus (Mailserver nicht erreichbar, Anmeldung oder Empfänger abgelehnt), verbraucht das keinen Abstand,
     * wie es auch nicht für die Tagesgrenze zählt: Der Abstand von vor dem Vermerk gilt wieder. Nur, wenn noch der steht,
     * den dieser Vermerk gesetzt hat; hat ein gleichzeitiger Lauf seither verschickt, bleibt dessen.
     */
    private function abstandZuruecknehmen(Jobsuchender $jobsuchender, ?\DateTimeImmutable $vorher): void
    {
        $gesetzt = $jobsuchender->getNaechsterVersandAb();
        if (null === $gesetzt) {
            return;
        }
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE jobsuchender SET naechster_versand_ab = :vorher WHERE id = :id AND naechster_versand_ab = :gesetzt',
            ['vorher' => $vorher?->format('Y-m-d H:i:s'), 'id' => $jobsuchender->getId(), 'gesetzt' => $gesetzt->format('Y-m-d H:i:s')],
        );
        $this->entityManager->refresh($jobsuchender);
    }

    private function naechsterVersuch(): \DateTimeImmutable
    {
        return $this->uhr->now()->modify(\sprintf('+%d minutes', self::MINUTEN_BIS_NAECHSTER_VERSUCH));
    }

    /**
     * Die Bewerbungsadresse, die am Treffer gilt: die vom Jobsuchenden geänderte oder eingetragene, sonst die erkannte
     * aus der Anzeige (Korrektur aus #298, vom PO am 30.12.2026 entschieden); null, wenn keine erkannt ist, er sie
     * entfernt hat oder seine Angabe sich nicht entschlüsseln lässt. Ohne eigene Angabe auch null, solange die KI den
     * Anzeigentext noch lesen wird oder liest (#326, F1): Erst danach gilt eine Adresse aus der Originalanzeige.
     */
    public function bewerbungsadresse(Sichtung $sichtung): ?string
    {
        $adresse = $this->adressen->amTreffer($sichtung);
        if (!$adresse->eigeneAngabe && $this->adressen->textlesungStehtAus($sichtung)) {
            return null;
        }

        return $adresse->wirksam();
    }

    /**
     * Die Übergabe an den Mailserver brach ab, die Mail kann angekommen sein: Sie wird sofort genau einmal wiederholt
     * (vom PO am 30.12.2026 entschieden; im ungünstigen Fall kommt sie doppelt an). Scheitert auch die Wiederholung, gleich
     * wie, ist unklar, ob eine der beiden ankam: Die Bewerbung wartet und wird nicht mehr wiederholt.
     *
     * @return bool true, wenn die Wiederholung angenommen wurde
     */
    private function einmalWiederholen(AutomatischeBewerbung $bewerbung, PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip, Email $mail, BewerbungsmailGescheitert $erster): bool
    {
        $kontext = ['bewerbung' => $bewerbung->getId(), 'grund' => $erster->grund->value];
        $this->logger->notice('Automatische Bewerbung {bewerbung}: Übergabe an den Mailserver abgebrochen ({grund}), ob die Mail ankam, ist unklar; einmal wiederholen', $kontext);
        try {
            $this->mailversand->verschicken($angaben, $passwort, $ip, $mail);

            return true;
        } catch (BewerbungsmailGescheitert|BewerbungsadresseAbgelehnt $e) {
            $bewerbung->versandUnklar($this->uhr->now());
            $this->entityManager->flush();
            $this->logger->warning('Automatische Bewerbung {bewerbung}: auch die Wiederholung scheiterte ({wiederholung}), ob die Mail ankam, ist unklar', [
                ...$kontext,
                'wiederholung' => $e instanceof BewerbungsmailGescheitert ? $e->grund->value : 'adresse_abgelehnt',
            ]);

            return false;
        }
    }

    /**
     * Der Mailtext, wenn er noch der ist, den die Vorbereitung geschrieben und die zweite KI geprüft hat; sonst null.
     */
    private function gepruefterText(AutomatischeBewerbung $bewerbung): ?string
    {
        $verschluesselt = $this->anschreiben->vonSichtung($bewerbung->getSichtung())?->getText();
        if (null === $verschluesselt) {
            return null;
        }
        try {
            $text = Anschreibenverwaltung::normalisiert($this->verschluesselung->entschluesseln($verschluesselt));
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }
        if ('' === $text || Bewerbungsvorbereitung::pruefsumme($text) !== $bewerbung->getMailtextPruefsumme()) {
            return null;
        }

        return $text;
    }

    /**
     * Ob an dieselbe Firma (normalisiert, wie der Jobsuchende sie sieht) in den letzten 90 Tagen schon eine Bewerbung
     * ging (§ 4.12): Ein anderer Treffer wechselte auf „Beworben“, automatisch oder von Hand, gleich in welchem Stand er
     * heute ist; oder für einen anderen Treffer ist ein echter Versand vermerkt, der gerade läuft oder bei dem unklar
     * ist, ob er ankam (dessen Treffer bleibt auf „Neu“ oder „Interessant“). Eine Mail im Probelauf zählt nicht.
     */
    private function firmaSchonBeworben(Sichtung $sichtung, \DateTimeImmutable $jetzt): bool
    {
        $firma = $sichtung->getStellenansicht()->getFirmaNormalisiert();
        $seit = $jetzt->modify(\sprintf('-%d days', self::TAGE_JE_FIRMA));
        foreach ($this->bewerbungen->echtVermerkteSeit($sichtung->getJobsuchender(), $seit, $sichtung) as $andere) {
            if ($andere->getSichtung()->getStellenansicht()->getFirmaNormalisiert() === $firma) {
                return true;
            }
        }
        /** @var list<StandVerlauf> $wechsel */
        $wechsel = $this->entityManager->createQuery(
            'SELECT v, s FROM '.StandVerlauf::class.' v JOIN v.sichtung s
             WHERE s.jobsuchender = :jobsuchender AND s.id <> :sichtung AND v.nach = :beworben AND v.am >= :seit',
        )
            ->setParameter('jobsuchender', $sichtung->getJobsuchender())
            ->setParameter('sichtung', $sichtung->getId())
            ->setParameter('beworben', Bewerbungsstand::Beworben)
            ->setParameter('seit', $seit)
            ->getResult();
        foreach ($wechsel as $eintrag) {
            if ($eintrag->getSichtung()->getStellenansicht()->getFirmaNormalisiert() === $firma) {
                return true;
            }
        }

        return false;
    }

    private function mail(AutomatischeBewerbung $bewerbung, Postfach $postfach, string $empfaenger, string $text, Anhang $anhang, bool $probelauf): Email
    {
        $betreff = $bewerbung->getBetreff() ?? 'Bewerbung als '.$bewerbung->getSichtung()->getStellenansicht()->getTitel();
        $mail = (new Email())
            ->from(new Address($postfach->getAdresse()))
            ->to(new Address($probelauf ? $postfach->getAdresse() : $empfaenger))
            ->subject($probelauf ? '[Probelauf] '.$betreff : $betreff)
            ->text($probelauf ? self::probelaufHinweis($empfaenger)."\n\n".$text."\n" : $text."\n");
        foreach ($anhang->dateien as $datei) {
            $mail->attach($datei->inhalt, $datei->dateiname, 'application/pdf');
        }

        return $mail;
    }

    /**
     * Ob sich die Adresse als Empfänger einer Mail angeben lässt (RFC 5322, wie Symfony Mime sie prüft). Das Muster der
     * Adresssuche ist großzügiger, etwa bei zwei Punkten hintereinander.
     */
    private static function istGueltigerEmpfaenger(string $adresse): bool
    {
        try {
            new Address($adresse);
        } catch (RfcComplianceException) {
            return false;
        }

        return true;
    }

    public static function probelaufHinweis(string $empfaenger): string
    {
        return \sprintf("Probelauf des Jobfinders: Diese Bewerbung wäre an %s gegangen. An die Firma ging nichts.\nSchaltest du den Versand auf „Echt“, holt der Jobfinder sie nach, solange die Stelle ausgeschrieben ist und der Treffer auf „Neu“ oder „Interessant“ steht.\n\n----------", $empfaenger);
    }

    /**
     * Der Versand scheiterte, bevor der Mailserver etwas bekam (Verbinden, TLS, Anmeldung): Die Bewerbung geht zurück.
     */
    private function gescheitert(AutomatischeBewerbung $bewerbung, AutomatischeBewerbungZustand $vorher, Postfach $postfach, BewerbungsmailGescheitert $e): Versandausgang
    {
        $jetzt = $this->uhr->now();
        $kontext = ['bewerbung' => $bewerbung->getId(), 'grund' => $e->grund->value];
        if (PostfachFehlergrund::AnmeldungAbgelehnt === $e->grund) {
            $postfach->anmeldungAbgelehnt($jetzt);
            $bewerbung->versandNichtBegonnen($vorher, self::HINWEIS_PAUSIERT, $jetzt);
        } else {
            $bewerbung->versandNichtBegonnen($vorher, self::HINWEIS_NICHT_ERREICHBAR, $jetzt);
        }
        $bewerbung->spaeterVersuchen($this->naechsterVersuch());
        $this->entityManager->flush();
        $this->logger->notice('Automatische Bewerbung {bewerbung}: Versand nicht begonnen ({grund})', $kontext);

        return Versandausgang::NichtBegonnen;
    }

    private function warten(AutomatischeBewerbung $bewerbung, Wartegrund $grund): Versandausgang
    {
        $bewerbung->vorDemVersandWarten($grund, $this->uhr->now());
        $this->entityManager->flush();
        $this->logger->info('Automatische Bewerbung {bewerbung} wartet vor dem Versand: {grund}', ['bewerbung' => $bewerbung->getId(), 'grund' => $grund->value]);

        return Versandausgang::Wartet;
    }

    /**
     * @param bool $spaeterVersuchen frühestens nach MINUTEN_BIS_NAECHSTER_VERSUCH erneut versuchen (Mailserver nicht
     *                               erreichbar, Anhang gerade nicht zu bilden)
     */
    private function hinweisen(AutomatischeBewerbung $bewerbung, string $hinweis, bool $spaeterVersuchen = false): Versandausgang
    {
        $bewerbung->versandHinweis($hinweis);
        if ($spaeterVersuchen) {
            $bewerbung->spaeterVersuchen($this->naechsterVersuch());
        }
        $this->entityManager->flush();

        return Versandausgang::Uebersprungen;
    }

    private static function kontoVerschickt(Jobsuchender $jobsuchender): bool
    {
        return $jobsuchender->istAutomatischBewerbenFreigegeben() && !$jobsuchender->ruht() && $jobsuchender->getVersand()->istEingeschaltet();
    }

    private static function standUndStelleErlauben(Sichtung $sichtung): bool
    {
        return \in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true)
            && $sichtung->getStellenansicht()->istAusgeschrieben();
    }

    /**
     * Beginn des Kalendertags in Europe/Berlin, zurückgerechnet in die Zeitzone von PHP, in der der Vermerk gespeichert
     * ist (versandVermerken()).
     */
    private static function tagesbeginn(\DateTimeImmutable $jetzt): \DateTimeImmutable
    {
        return Kalendertag::beginn($jetzt);
    }

    /**
     * @param list<AutomatischeBewerbung> $bewerbungen
     *
     * @return list<AutomatischeBewerbung>
     */
    private function inReihenfolge(array $bewerbungen): array
    {
        $scores = [];
        foreach ($this->bewertungen->aktuelleVonSichtungen(array_map(static fn (AutomatischeBewerbung $b): int => (int) $b->getSichtung()->getId(), $bewerbungen)) as $sichtungId => $bewertung) {
            $scores[$sichtungId] = $bewertung->getScore();
        }
        usort($bewerbungen, static function (AutomatischeBewerbung $a, AutomatischeBewerbung $b) use ($scores): int {
            $sa = $a->getSichtung();
            $sb = $b->getSichtung();

            return [Bewerbungsstand::Interessant === $sb->getBewerbungsstand(), $scores[(int) $sb->getId()] ?? -1, (int) $sa->getId()]
                <=> [Bewerbungsstand::Interessant === $sa->getBewerbungsstand(), $scores[(int) $sa->getId()] ?? -1, (int) $sb->getId()];
        });

        return $bewerbungen;
    }
}
