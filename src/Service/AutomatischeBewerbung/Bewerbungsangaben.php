<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Jobsuchender;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gehaltswunsch und Startdatum des Jobsuchenden für automatische Bewerbungen (Konzept § 4.12, #302): einmal in den
 * Einstellungen hinterlegt, als freier Text, nur verschlüsselt gespeichert (Verfahren und Server-Schlüssel wie der
 * Lebenslauf). Sie gehen immer an die schreibende KI, in den Mailtext nur, wenn die Anzeige danach fragt; das
 * entscheidet die KI (VerlangteAngaben, Korrektur zu #302).
 */
final readonly class Bewerbungsangaben
{
    /** Höchstlänge je Angabe in Zeichen */
    public const int HOECHSTLAENGE = 200;

    public function __construct(
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    public function von(Jobsuchender $jobsuchender): Bewerbungsangabenstand
    {
        $entschluesselbar = true;
        $entschluesseln = function (?string $verschluesselt) use (&$entschluesselbar): ?string {
            if (null === $verschluesselt) {
                return null;
            }
            try {
                return $this->verschluesselung->entschluesseln($verschluesselt);
            } catch (ApiKeyNichtEntschluesselbar) {
                $entschluesselbar = false;

                return null;
            }
        };
        $gehaltswunsch = $entschluesseln($jobsuchender->getGehaltswunsch());
        $startdatum = $entschluesseln($jobsuchender->getStartdatum());

        return new Bewerbungsangabenstand($gehaltswunsch, $startdatum, $entschluesselbar);
    }

    /**
     * Speichert beide Angaben; leer heißt keine.
     *
     * @throws ServerSchluesselFehlt ohne LLM_KEY_SCHLUESSEL (dann bleibt alles, wie es war)
     */
    public function speichern(Jobsuchender $jobsuchender, string $gehaltswunsch, string $startdatum): void
    {
        $verschluesselt = function (string $text): ?string {
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));

            return '' === $text ? null : $this->verschluesselung->verschluesseln($text);
        };
        $jobsuchender->bewerbungsangabenAendern($verschluesselt($gehaltswunsch), $verschluesselt($startdatum));
        $this->entityManager->flush();
    }
}
