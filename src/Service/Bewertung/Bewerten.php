<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Datengrundlage;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Repository\KandidatenprofilRepository;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmPausiert;
use App\Service\Llm\Prompts;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Bewertet einen Treffer mit einem LLM-Call gegen das Kandidatenprofil (Konzept § 4.6, ADR 0001) und speichert das
 * Ergebnis als neue Bewertung, versioniert nach Modell und Prompt-Version. Eine vorhandene Bewertung wird nie
 * geändert; welche Treffer bewertet werden sollen, entscheidet der Aufrufer.
 *
 * Kein Call ohne Kandidatenprofil oder mit leerem Lebenslauf und keiner für Sichtungen, die kein Treffer sind oder
 * auf „Verworfen“ bzw. „Absage“ stehen. Eine ungültige Antwort speichert nichts und wird geloggt; den Call
 * protokolliert Llm trotzdem.
 */
final readonly class Bewerten
{
    public const string PROMPT = 'bewertung';

    public function __construct(
        private Llm $llm,
        private Prompts $prompts,
        private KandidatenprofilRepository $kandidatenprofile,
        private Bewertungseingabe $eingabe,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws LlmPausiert wenn für den Jobsuchenden gerade keine LLM-Calls gehen (Tageslimit erreicht, Guthaben
     *                     aufgebraucht: dann eine Stunde Pause, #285)
     */
    public function bewerten(Sichtung $sichtung): Bewertungsergebnis
    {
        if (!self::istBewertbar($sichtung)) {
            return Bewertungsergebnis::nichtBewertbar();
        }

        $jobsuchender = $sichtung->getJobsuchender();
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            return Bewertungsergebnis::ohneKandidatenprofil();
        }

        $prompt = $this->prompts->laden(self::PROMPT);
        $anfrage = new LlmAnfrage(
            $prompt->text,
            $this->eingabe->fuer($profil, $sichtung->getStelle()),
            Bewertungsantwort::SCHEMA,
            LlmZweck::Bewerten,
            $jobsuchender,
        );

        try {
            $antwort = $this->llm->anfragen($anfrage);
        } catch (LlmFehler $fehler) {
            // Llm hat den Fehler schon geloggt.
            return Bewertungsergebnis::fehler($fehler->getMessage(), $fehler->verbrauch, $fehler->grund);
        }

        try {
            $geprueft = Bewertungsantwort::pruefen($antwort->daten);
        } catch (UngueltigeBewertungsantwort $fehler) {
            // Ohne die Antwort selbst: Sie kann Angaben aus dem Lebenslauf wiedergeben.
            $this->logger->warning('Bewertung von Sichtung {sichtung} ungültig: {fehler}', [
                'sichtung' => $sichtung->getId(),
                'fehler' => $fehler->getMessage(),
                'modell' => $antwort->verbrauch->modell,
                'prompt_version' => $prompt->version,
            ]);

            return Bewertungsergebnis::fehler('ungültige Antwort: '.$fehler->getMessage(), $antwort->verbrauch);
        }

        // Von einer Stelle aus Mails sind oft nur Titel, Firma und Ort bekannt (Konzept § 4.3, #251); nicht, wenn ein
        // Einzelvorschlag von StepStone die Beschreibung der Stelle nennt (#320).
        if ($sichtung->getStelle()->fuer($jobsuchender)->hatNurAngabenAusMails()) {
            $geprueft = $geprueft->mitDatengrundlage(Datengrundlage::Duenn);
        }

        $bewertung = new Bewertung($sichtung, $geprueft, $antwort->verbrauch->modell, $prompt->version, $this->uhr->now());
        $this->entityManager->persist($bewertung);
        $this->entityManager->flush();

        return Bewertungsergebnis::bewertet($bewertung, $antwort->verbrauch);
    }

    /**
     * Nur Treffer werden bewertet, nicht bei „Verworfen“ und „Absage“ (Konzept § 3, § 4.6).
     */
    public static function istBewertbar(Sichtung $sichtung): bool
    {
        return $sichtung->istTreffer()
            && !\in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Verworfen, Bewerbungsstand::Absage], true);
    }
}
