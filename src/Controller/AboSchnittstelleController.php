<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Service\ClaudeAbo\AboAuftraege;
use App\Service\ClaudeAbo\AboRueckgabe;
use App\Service\ClaudeAbo\AboSchluesselverwaltung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Die Abo-Schnittstelle (Konzept § 4.12, ADR 0011 A10, #306): Über sie holt die geplante Aufgabe im Claude-Konto des
 * Jobsuchenden offene Schreib- und Prüfaufträge ab und gibt die Ergebnisse zurück. Mehr kann sie nicht: kein Versand,
 * keine anderen Daten, kein Ändern von Einstellungen.
 *
 * Zugang nur mit dem Abo-Schlüssel des Kontos im Header `Authorization: Bearer …`, ohne Sitzung und ohne Cookie; die
 * Firewall `abo_schnittstelle` lässt die Pfade unter `/api/abo/` deshalb ohne Anmeldung durch, und jede Aktion prüft
 * den Schlüssel selbst (schluesselPruefen()). Ohne gültigen Schlüssel 401, für Konten ohne Freigabe zum automatischen
 * Bewerben oder ruhende Konten 403. Der Schlüssel kommt in kein Log.
 */
final class AboSchnittstelleController extends AbstractController
{
    /** Größte Rückgabe, die angenommen wird (ein Anschreiben hat höchstens 20.000 Zeichen) */
    public const int HOECHSTENS_BYTES = 200_000;

    public function __construct(
        private readonly AboSchluesselverwaltung $schluessel,
        private readonly AboAuftraege $auftraege,
    ) {
    }

    #[Route('/api/abo/auftraege', name: 'abo_auftraege', methods: ['GET'])]
    public function auftraege(Request $request): JsonResponse
    {
        $jobsuchender = $this->schluesselPruefen($request);
        if ($jobsuchender instanceof JsonResponse) {
            return $jobsuchender;
        }

        return self::jsonAntwort([
            'auftraege' => array_map(static fn ($auftrag): array => $auftrag->alsJson(), $this->auftraege->offene($jobsuchender)),
        ]);
    }

    #[Route('/api/abo/auftraege/{id}', name: 'abo_auftrag_zurueckgeben', requirements: ['id' => '[a-z0-9-]{1,100}'], methods: ['POST'])]
    public function zurueckgeben(Request $request, string $id): JsonResponse
    {
        $jobsuchender = $this->schluesselPruefen($request);
        if ($jobsuchender instanceof JsonResponse) {
            return $jobsuchender;
        }
        $inhalt = $request->getContent();
        if (\strlen($inhalt) > self::HOECHSTENS_BYTES) {
            return self::jsonAntwort(['fehler' => 'Die Rückgabe ist zu groß.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        try {
            $koerper = json_decode($inhalt, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $koerper = null;
        }
        $antwort = \is_array($koerper) ? ($koerper['antwort'] ?? null) : null;
        if (!\is_array($antwort) || array_is_list($antwort) && [] !== $antwort) {
            return self::jsonAntwort(['fehler' => 'Erwartet wird ein JSON-Objekt {"antwort": {…}} mit der Antwort nach dem Schema des Auftrags.'], Response::HTTP_BAD_REQUEST);
        }
        /** @var array<string, mixed> $antwort */
        $ergebnis = $this->auftraege->zurueckgeben($jobsuchender, $id, $antwort);

        return self::jsonAntwort(['ergebnis' => $ergebnis->value], AboRueckgabe::NichtOffen === $ergebnis ? Response::HTTP_CONFLICT : Response::HTTP_OK);
    }

    /**
     * @return Jobsuchender|JsonResponse das Konto des Schlüssels oder die Fehlerantwort
     */
    private function schluesselPruefen(Request $request): Jobsuchender|JsonResponse
    {
        $kopf = (string) $request->headers->get('Authorization', '');
        $schluessel = 1 === preg_match('/^Bearer\s+(\S+)$/i', trim($kopf), $teile) ? $teile[1] : '';
        $gefunden = '' === $schluessel ? null : $this->schluessel->anmelden($schluessel);
        if (null === $gefunden) {
            $antwort = self::jsonAntwort(['fehler' => 'Ohne gültigen Abo-Schlüssel kein Zugang.'], Response::HTTP_UNAUTHORIZED);
            $antwort->headers->set('WWW-Authenticate', 'Bearer');

            return $antwort;
        }
        $jobsuchender = $gefunden->getJobsuchender();
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben() || $jobsuchender->ruht()) {
            return self::jsonAntwort(['fehler' => 'Für dieses Konto ist das Schreiben über das Claude-Abo gerade nicht möglich.'], Response::HTTP_FORBIDDEN);
        }

        return $jobsuchender;
    }

    /**
     * @param array<string, mixed> $daten
     */
    private static function jsonAntwort(array $daten, int $status = Response::HTTP_OK): JsonResponse
    {
        $antwort = new JsonResponse($daten, $status);
        $antwort->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $antwort->headers->set('Cache-Control', 'no-store');

        return $antwort;
    }
}
