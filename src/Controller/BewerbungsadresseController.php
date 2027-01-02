<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Message\AdresssucheErneut;
use App\Repository\SichtungRepository;
use App\Service\Bewerbungsadresse\AllgemeineAdresse;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Webseitensuchen;
use App\Service\Llm\ServerSchluesselFehlt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Bewerbungsadresse an einem Treffer (#299, Konzept § 4.12): Der Jobsuchende ändert sie, entfernt sie, nimmt
 * wieder die erkannte, übernimmt eine allgemeine Adresse der Firma (#365) oder lässt erneut suchen (#366). Nur für Konten, die für das automatische Bewerben freigegeben sind (Entscheidung des PO vom
 * 29.12.2026), und nur an eigenen Treffern; sonst ergibt jede Aktion 404.
 */
final class BewerbungsadresseController extends AbstractController
{
    private const string OHNE_SCHLUESSEL = 'Die Bewerbungsadresse lässt sich nicht speichern: Auf dem Server fehlt der Schlüssel für die Verschlüsselung (LLM_KEY_SCHLUESSEL). Wende dich an den Admin.';

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Bewerbungsadressen $bewerbungsadressen,
        private readonly Webseitensuchen $webseitensuchen,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[Route('/treffer/{id}/bewerbungsadresse', name: 'bewerbungsadresse_aendern', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function aendern(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        $adresse = Bewerbungsadressen::gueltig($request->request->getString('adresse'));
        if (null === $adresse) {
            $this->addFlash('fehler', 'Das ist keine gültige Mailadresse. Die Bewerbungsadresse ist unverändert.');

            return $this->zurueck($sichtung);
        }
        try {
            $eigene = $this->bewerbungsadressen->aendern($sichtung, $adresse);
        } catch (ServerSchluesselFehlt) {
            $this->addFlash('fehler', self::OHNE_SCHLUESSEL);

            return $this->zurueck($sichtung);
        }
        $this->addFlash('erfolg', $eigene
            ? \sprintf('Die Bewerbungsadresse ist jetzt %s. Sie geht der erkannten vor.', $adresse)
            : \sprintf('%s ist die erkannte Bewerbungsadresse; es gilt wieder die aus der Anzeige.', $adresse));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/bewerbungsadresse/entfernen', name: 'bewerbungsadresse_entfernen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function entfernen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        $this->bewerbungsadressen->entfernen($sichtung);
        $this->addFlash('erfolg', 'Die Bewerbungsadresse ist entfernt. Der Treffer hat jetzt keine, auch wenn die Anzeige eine nennt.');

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/bewerbungsadresse/zuruecksetzen', name: 'bewerbungsadresse_zuruecksetzen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function zuruecksetzen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        $this->bewerbungsadressen->zuruecksetzen($sichtung);
        $this->addFlash('erfolg', 'Es gilt wieder die Bewerbungsadresse aus der Anzeige.');

        return $this->zurueck($sichtung);
    }

    /**
     * Übernimmt eine allgemeine Adresse der Firma (info@, kontakt@ …) als eigene Angabe (#365, Regel 2, K2). Nur eine
     * Adresse, die der Treffer gerade zum Übernehmen anbietet (TrefferAdresse::allgemeineAdressen()); danach gilt sie wie
     * eine eingetragene, und eine Bewerbung, die nur auf die Adresse wartete, ist beim nächsten Lauf wieder versandfertig
     * (#325). Von „Wartet auf dich“ (ziel=bewerbungen) geht es dorthin zurück, sonst zur Detailansicht.
     */
    #[Route('/treffer/{id}/bewerbungsadresse/uebernehmen', name: 'bewerbungsadresse_uebernehmen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function uebernehmen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        $adresse = mb_strtolower(trim($request->request->getString('adresse')));
        $angeboten = array_map(static fn (AllgemeineAdresse $allgemein): string => $allgemein->adresse, $this->bewerbungsadressen->amTreffer($sichtung)->allgemeineAdressen());
        if (!\in_array($adresse, $angeboten, true)) {
            $this->addFlash('fehler', 'Diese Adresse bietet der Treffer gerade nicht zum Übernehmen an. Die Bewerbungsadresse ist unverändert.');

            return $this->zurueck($sichtung, $request);
        }
        try {
            $this->bewerbungsadressen->aendern($sichtung, $adresse);
        } catch (ServerSchluesselFehlt) {
            $this->addFlash('fehler', self::OHNE_SCHLUESSEL);

            return $this->zurueck($sichtung, $request);
        }
        $this->addFlash('erfolg', \sprintf('%s ist jetzt deine Bewerbungsadresse für diesen Treffer, wie eine selbst eingetragene. Eine Bewerbung, die nur auf die Adresse wartete, ist beim nächsten Lauf wieder versandfertig.', $adresse));

        return $this->zurueck($sichtung, $request);
    }

    /**
     * „Erneut suchen“ (#366, Regel 4): nur, wenn die Suche abgeschlossen ist und keine Bewerbungsadresse ergab, nichts
     * aussteht und heute für diese Anzeige noch nicht erneut gesucht wurde (TrefferAdresse::$erneutSuchen). Der Worker
     * ruft die Originalanzeige noch einmal ab, danach beginnt die Suche auf der Webseite der Firma mit neuer Websuche.
     */
    #[Route('/treffer/{id}/bewerbungsadresse/erneut-suchen', name: 'bewerbungsadresse_erneut_suchen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function erneutSuchen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        if (!$this->bewerbungsadressen->amTreffer($sichtung)->erneutSuchen || !$this->webseitensuchen->erneutVormerken($sichtung)) {
            $this->addFlash('fehler', 'Erneut suchen geht gerade nicht: Entweder läuft die Suche noch, der Treffer hat eine Bewerbungsadresse, oder für diese Anzeige wurde heute schon erneut gesucht.');

            return $this->zurueck($sichtung, $request);
        }
        $this->bus->dispatch(new AdresssucheErneut($id));
        $this->addFlash('erfolg', 'Die Suche nach der Bewerbungsadresse beginnt neu: erst die Originalanzeige, dann die Webseite der Firma. Bis das neue Ergebnis da ist, bleibt das bisherige sichtbar.');

        return $this->zurueck($sichtung, $request);
    }

    private function zurueck(Sichtung $sichtung, ?Request $request = null): RedirectResponse
    {
        if ('bewerbungen' === $request?->request->getString('ziel')) {
            return $this->redirect($this->generateUrl('bewerbungen').'#wartende-bewerbung-'.$sichtung->getId(), Response::HTTP_SEE_OTHER);
        }

        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#bewerbungsadresse', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }

        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function csrfPruefen(int $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid('bewerbungsadresse-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
