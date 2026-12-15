<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

use App\Entity\Anschreiben;
use App\Entity\Sichtung;
use App\Message\AnschreibenEntwerfen;
use App\Repository\AnschreibenRepository;
use App\Repository\KandidatenprofilRepository;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ApiKeyZustand;
use App\Service\Llm\Llm;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Anschreiben an Treffern (Konzept § 4.11, #215): anzeigen, von Hand speichern und einen KI-Entwurf beim Worker
 * anfordern. Den Entwurf selbst schreibt Anschreibenentwurf im Worker.
 *
 * Der Text steht nur verschlüsselt in der Datenbank, mit Verfahren und Server-Schlüssel wie Lebenslauf und
 * Ansprechpartner (`sodium_crypto_secretbox` mit LLM_KEY_SCHLUESSEL, ADR 0006, ADR 0010 B3). Ohne den Schlüssel lässt
 * sich nichts speichern und nichts entwerfen. Ob der Treffer dem Jobsuchenden gehört, prüft der Aufrufer.
 *
 * „Anschreiben entwerfen“ ist aus, solange einer dieser Gründe gilt (sperrgrund()): kein Server-Schlüssel, ein Entwurf
 * läuft schon, wartendes Konto oder Konto in der Löschfrist, kein Kandidatenprofil mit Lebenslauf, kein gültiger eigener
 * API-Key (die KI-Freigabe gilt nicht), Tageslimit für Anschreiben erreicht, Guthaben aufgebraucht. Ein POST am Knopf
 * vorbei schickt dann nichts an den Worker.
 */
final readonly class Anschreibenverwaltung
{
    public const string OHNE_SERVER_SCHLUESSEL = 'Auf diesem Server fehlt LLM_KEY_SCHLUESSEL, deshalb lässt sich kein Anschreiben speichern.';
    public const string OHNE_KANDIDATENPROFIL = 'Für einen Entwurf braucht es ein Kandidatenprofil mit Lebenslauf.';
    public const string ENTWURF_LAEUFT = 'Ein Entwurf wird gerade geschrieben.';
    public const string KONTO_WARTET = 'Dein Konto wartet auf die Zulassung; bis dahin finden keine LLM-Calls statt.';
    public const string KONTO_IN_LOESCHFRIST = 'Dein Konto ist in der Löschfrist; es finden keine LLM-Calls statt.';
    public const string OHNE_API_KEY = 'Anschreiben brauchen einen eigenen API-Key. Hinterlege ihn in den Einstellungen.';
    public const string NUR_FREIGABE = 'Anschreiben brauchen einen eigenen API-Key; über die KI-Freigabe des Betreibers laufen sie nicht.';
    public const string GUTHABEN_AUFGEBRAUCHT = 'Anthropic meldet, dass das Guthaben deines Kontos aufgebraucht ist. Morgen geht es wieder, oder du lädst Guthaben in der Anthropic-Console auf.';

    public function __construct(
        private AnschreibenRepository $anschreiben,
        private KandidatenprofilRepository $kandidatenprofile,
        private ApiKeyVerschluesselung $verschluesselung,
        private Llm $llm,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Ob ein gültiger LLM_KEY_SCHLUESSEL gesetzt ist; ohne ihn lässt sich kein Anschreiben speichern.
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    public function stand(Sichtung $sichtung): Anschreibenstand
    {
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        $text = null;
        $entschluesselbar = true;
        if (null !== $anschreiben?->getText()) {
            try {
                $text = $this->verschluesselung->entschluesseln($anschreiben->getText());
            } catch (ApiKeyNichtEntschluesselbar) {
                $entschluesselbar = false;
            }
        }
        $jobsuchender = $sichtung->getJobsuchender();
        [$sperrgrund, $inEinstellungen] = $this->sperre($sichtung, $anschreiben);

        return new Anschreibenstand(
            $text,
            $entschluesselbar,
            $anschreiben?->entwurfLaeuft($this->uhr->now()) ?? false,
            $anschreiben?->getEntwurfFehler(),
            $anschreiben?->getModell(),
            $anschreiben?->getEntworfenAm(),
            null === $anschreiben?->getText() ? null : $anschreiben->getGeaendertAm(),
            $sperrgrund,
            $inEinstellungen,
            $this->istEingerichtet() && $entschluesselbar,
            $this->llm->restAnschreibenHeute($jobsuchender),
            $this->llm->tageslimitAnschreiben($jobsuchender),
        );
    }

    /**
     * Warum der Jobsuchende für diesen Treffer gerade keinen Entwurf anfordern kann; null, wenn es geht.
     */
    public function sperrgrund(Sichtung $sichtung): ?string
    {
        return $this->sperre($sichtung, $this->anschreiben->vonSichtung($sichtung))[0];
    }

    /**
     * Speichert den Text von Hand; legt das Anschreiben an, wenn es noch keins gibt. Ein leerer Text bleibt leer.
     *
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function speichern(Sichtung $sichtung, string $text): void
    {
        $verschluesselt = $this->verschluesselung->verschluesseln(self::normalisiert($text));
        $jetzt = $this->uhr->now();
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        if (null === $anschreiben) {
            $anschreiben = new Anschreiben($sichtung, $jetzt);
            $this->entityManager->persist($anschreiben);
        }
        $anschreiben->textAendern($verschluesselt, $jetzt);
        $this->entityManager->flush();
    }

    /**
     * Fordert einen Entwurf beim Worker an. Der Aufrufer prüft vorher sperrgrund().
     */
    public function entwurfAnfordern(Sichtung $sichtung): void
    {
        $jetzt = $this->uhr->now();
        // Auf ganze Sekunden, wie der Zeitpunkt in der Datenbank steht; sonst passte die Message nie
        $angefordertAm = $jetzt->setTime((int) $jetzt->format('G'), (int) $jetzt->format('i'), (int) $jetzt->format('s'));
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        if (null === $anschreiben) {
            $anschreiben = new Anschreiben($sichtung, $angefordertAm);
            $this->entityManager->persist($anschreiben);
        }
        $anschreiben->entwurfAnfordern($angefordertAm);
        $this->entityManager->flush();

        $this->bus->dispatch(new AnschreibenEntwerfen(
            $sichtung->getId() ?? throw new \LogicException('Nur gespeicherte Sichtungen haben ein Anschreiben.'),
            $angefordertAm,
        ));
    }

    /**
     * Zeilenenden vereinheitlicht, außen ohne Leerraum.
     */
    public static function normalisiert(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    /**
     * @return array{?string, bool} Sperrgrund und ob er sich in den Einstellungen beheben lässt
     */
    private function sperre(Sichtung $sichtung, ?Anschreiben $anschreiben): array
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if (!$this->istEingerichtet()) {
            return [self::OHNE_SERVER_SCHLUESSEL, false];
        }
        if (true === $anschreiben?->entwurfLaeuft($this->uhr->now())) {
            return [self::ENTWURF_LAEUFT, false];
        }
        if ($jobsuchender->istInLoeschfrist()) {
            return [self::KONTO_IN_LOESCHFRIST, false];
        }
        if ($jobsuchender->istWartend()) {
            return [self::KONTO_WARTET, false];
        }
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            return [self::OHNE_KANDIDATENPROFIL, false];
        }
        if (!$this->llm->istFuerAnschreibenEingerichtet($jobsuchender)) {
            $weg = $this->llm->zustand($jobsuchender);

            return [match (true) {
                $weg->istUeberFreigabe() => self::NUR_FREIGABE,
                ApiKeyZustand::Fehlt === $weg->eigenerKey => self::OHNE_API_KEY,
                default => $weg->eigenerKey->hinweis(),
            }, true];
        }
        if ($this->llm->restAnschreibenHeute($jobsuchender) <= 0) {
            return [\sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht. Morgen geht es wieder, oder du erhöhst es in den Einstellungen.', $this->llm->tageslimitAnschreiben($jobsuchender)), true];
        }
        if ($this->llm->eigenesGuthabenAufgebraucht($jobsuchender)) {
            return [self::GUTHABEN_AUFGEBRAUCHT, false];
        }

        return [null, false];
    }
}
