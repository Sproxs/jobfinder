<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Service\KiFreigabe\KiFreigabeAnfragen;
use App\Service\KiFreigabe\KiFreigaben;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Die KI-Freigabe aus Sicht des Jobsuchenden (ADR 0008): den gezeigten Funktionen zustimmen, eine Funktion ablehnen
 * oder beenden (#287), die ganze Freigabe beenden, die
 * Tageslimits senken (das für Anschreiben seit #288) und den Hinweis auf eine vom Admin beendete Freigabe ausblenden, dazu die Freigabe anfragen und
 * die Anfrage zurückziehen (#197). Alles POST mit CSRF-Token
 * (ungültig → 403), immer nur für den angemeldeten Jobsuchenden. Geschaltet wird die Freigabe in der Kontenliste
 * (KontenController).
 */
final class KiFreigabeController extends AbstractController
{
    /** Größter Wert der Spalte ki_freigabe.tageslimit_jobsuchender (INT) */
    private const int TAGESLIMIT_HOECHSTENS = 2147483647;

    public function __construct(
        private readonly KiFreigaben $kiFreigaben,
        private readonly KiFreigabeAnfragen $anfragen,
    ) {
    }

    /**
     * „KI-Freigabe anfragen“ (#197): nur ohne gültigen eigenen Key, ohne Freigabe, ohne offene Anfrage und nicht
     * innerhalb von 30 Tagen nach einer Ablehnung; sonst ändert ein POST nichts. Die Anfrage gilt als Zustimmung.
     */
    #[Route('/einstellungen/ki-freigabe/anfragen', name: 'ki_freigabe_anfragen', methods: ['POST'])]
    public function anfragen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-anfragen', $request);

        if ($this->anfragen->anfragen($jobsuchender)) {
            $this->addFlash('erfolg', 'Deine Anfrage ist beim Betreiber. Gibt er die KI frei, wirkt sie sofort; du bekommst dann eine Mail.');
        } else {
            $this->addFlash('fehler', 'Du kannst die KI-Freigabe gerade nicht anfragen. Nichts geändert.');
        }

        return $this->zurueck($request);
    }

    #[Route('/einstellungen/ki-freigabe/anfrage-zurueckziehen', name: 'ki_freigabe_anfrage_zurueckziehen', methods: ['POST'])]
    public function anfrageZurueckziehen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-anfrage-zurueckziehen', $request);

        if ($this->anfragen->zurueckziehen($jobsuchender)) {
            $this->addFlash('erfolg', 'Deine Anfrage der KI-Freigabe ist zurückgezogen.');
        }

        return $this->zurueck($request);
    }

    #[Route('/einstellungen/ki-freigabe/zustimmen', name: 'ki_freigabe_zustimmen', methods: ['POST'])]
    public function zustimmen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-zustimmen', $request);

        // Nur die Funktionen, die der Hinweis gezeigt hat (#287)
        $zugestimmt = $this->kiFreigaben->zustimmen($jobsuchender, KiFunktion::ausWerten($request->request->all('funktionen')));
        if (null === $zugestimmt) {
            $this->addFlash('fehler', 'Für dich gibt es keine KI-Freigabe (mehr).');
        } elseif ([] === $zugestimmt) {
            $this->addFlash('fehler', 'Diese Funktionen sind nicht (mehr) freigegeben oder schon zugestimmt. Nichts geändert.');
        } else {
            $this->addFlash('erfolg', \sprintf('Du nutzt jetzt die KI über den Betreiber für %s, solange du keinen eigenen API-Key hinterlegt hast; beenden kannst du das jederzeit in den Einstellungen.', KiFunktion::aufzaehlen($zugestimmt)));
        }

        return $this->zurueck($request);
    }

    #[Route('/einstellungen/ki-freigabe/beenden', name: 'ki_freigabe_beenden', methods: ['POST'])]
    public function beenden(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-beenden', $request);

        if ($this->kiFreigaben->beendenDurchJobsuchenden($jobsuchender)) {
            $this->addFlash('erfolg', 'Die KI-Freigabe ist beendet. Über den Betreiber wird für dich nichts mehr an Anthropic geschickt; vorhandene Bewertungen bleiben.');
        }

        return $this->zurueck($request);
    }

    /**
     * Eine Funktion aus der Freigabe nehmen (#287): „Ablehnen“ im Hinweis zu einer wartenden Funktion und „Beenden“ in
     * den Einstellungen. War es die letzte, endet die ganze Freigabe, ohne Mail.
     */
    #[Route('/einstellungen/ki-freigabe/funktion-beenden', name: 'ki_freigabe_funktion_beenden', methods: ['POST'])]
    public function funktionBeenden(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-funktion-beenden', $request);

        $funktion = KiFunktion::tryFrom($request->request->getString('funktion'));
        $ergebnis = null === $funktion ? null : $this->kiFreigaben->funktionBeendenDurchJobsuchenden($jobsuchender, $funktion);
        if (null === $funktion || null === $ergebnis) {
            $this->addFlash('fehler', 'Diese Funktion ist in deiner KI-Freigabe nicht (mehr) freigegeben. Nichts geändert.');
        } elseif (KiFreigaben::FREIGABE_BEENDET === $ergebnis) {
            $this->addFlash('erfolg', \sprintf('%s über den Betreiber ist beendet. Das war die letzte Funktion, deshalb ist die ganze KI-Freigabe beendet; über den Betreiber wird für dich nichts mehr an Anthropic geschickt.', $funktion->bezeichnung()));
        } else {
            $this->addFlash('erfolg', \sprintf('%s über den Betreiber ist beendet; dafür wird über den Betreiber nichts mehr an Anthropic geschickt. Die übrigen Funktionen deiner KI-Freigabe laufen weiter.', $funktion->bezeichnung()));
        }

        return $this->zurueck($request);
    }

    #[Route('/einstellungen/ki-freigabe/tageslimit', name: 'ki_freigabe_tageslimit', methods: ['POST'])]
    public function tageslimit(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-tageslimit', $request);

        $freigabe = $this->kiFreigaben->offeneVon($jobsuchender);
        if (null === $freigabe) {
            $this->addFlash('fehler', 'Für dich gibt es keine KI-Freigabe (mehr).');

            return $this->zurueck($request);
        }
        $eingabe = trim($request->request->getString('tageslimit'));
        $wert = '' === $eingabe ? null : (1 === preg_match('/^\d{1,10}$/', $eingabe) ? (int) $eingabe : -1);
        if (null !== $wert && ($wert < 0 || $wert > self::TAGESLIMIT_HOECHSTENS || $wert > $freigabe->getTageslimit())) {
            $this->addFlash('fehler', \sprintf('Das Tageslimit über den Betreiber lässt sich nur senken: eine ganze Zahl von 0 bis %d (leer = %d). Nichts geändert.', $freigabe->getTageslimit(), $freigabe->getTageslimit()));

            return $this->zurueck($request);
        }

        $this->kiFreigaben->tageslimitSenken($jobsuchender, $wert);
        $this->addFlash('erfolg', \sprintf('Das Tageslimit über den Betreiber ist jetzt %d Calls pro Tag.', $freigabe->wirksamesTageslimit()));

        return $this->zurueck($request);
    }

    /**
     * Das Tageslimit für Anschreiben der Freigabe senken (#288); leer = wieder das des Admins.
     */
    #[Route('/einstellungen/ki-freigabe/tageslimit-anschreiben', name: 'ki_freigabe_tageslimit_anschreiben', methods: ['POST'])]
    public function tageslimitAnschreiben(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-tageslimit-anschreiben', $request);

        $freigabe = $this->kiFreigaben->offeneVon($jobsuchender);
        if (null === $freigabe) {
            $this->addFlash('fehler', 'Für dich gibt es keine KI-Freigabe (mehr).');

            return $this->zurueck($request);
        }
        $eingabe = trim($request->request->getString('tageslimit'));
        $wert = '' === $eingabe ? null : (1 === preg_match('/^\d{1,10}$/', $eingabe) ? (int) $eingabe : -1);
        if (null !== $wert && ($wert < 0 || $wert > self::TAGESLIMIT_HOECHSTENS || $wert > $freigabe->getTageslimitAnschreiben())) {
            $this->addFlash('fehler', \sprintf('Das Tageslimit für Anschreiben über den Betreiber lässt sich nur senken: eine ganze Zahl von 0 bis %d (leer = %d). Nichts geändert.', $freigabe->getTageslimitAnschreiben(), $freigabe->getTageslimitAnschreiben()));

            return $this->zurueck($request);
        }

        $this->kiFreigaben->tageslimitAnschreibenSenken($jobsuchender, $wert);
        $this->addFlash('erfolg', \sprintf('Das Tageslimit für Anschreiben über den Betreiber ist jetzt %d Calls pro Tag.', $freigabe->wirksamesTageslimitAnschreiben()));

        return $this->zurueck($request);
    }

    #[Route('/einstellungen/ki-freigabe/hinweis-ausblenden', name: 'ki_freigabe_hinweis_ausblenden', methods: ['POST'])]
    public function hinweisAusblenden(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('ki-freigabe-hinweis-ausblenden', $request);

        $this->kiFreigaben->hinweisAusblenden($jobsuchender);

        return $this->zurueck($request);
    }

    private function zurueck(Request $request): Response
    {
        // Nur feste Ziele, keine Adresse aus der Anfrage; beim Treffer nur eine Nummer, die Detailansicht prüft selbst,
        // ob der Treffer dem Jobsuchenden gehört
        $ziel = $request->request->getString('ziel');
        if ('trefferliste' === $ziel) {
            return $this->redirectToRoute('startseite', status: Response::HTTP_SEE_OTHER);
        }
        $treffer = $request->request->getString('treffer');
        if ('treffer' === $ziel && 1 === preg_match('/^[1-9]\d{0,17}$/', $treffer)) {
            return $this->redirectToRoute('treffer_detail', ['id' => (int) $treffer, '_fragment' => 'bewertung'], Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'ki-freigabe'], Response::HTTP_SEE_OTHER);
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
