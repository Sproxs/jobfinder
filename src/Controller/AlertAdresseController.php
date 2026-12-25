<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\NichtErkannteMails;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Aktionen zur Alert-Adresse in den Einstellungen (Konzept § 4.1, § 4.3, #250): neue Adresse erzeugen und nicht
 * erkannte Mails einzeln löschen. Angezeigt wird beides im EinstellungenController.
 *
 * Ohne eingerichtetes Alert-Postfach gibt es die Funktion nicht (404). Jede Aktion ist ein POST mit CSRF-Token
 * (ungültig → 403) und betrifft nur den angemeldeten Jobsuchenden; Mails anderer gibt es für ihn nicht (404).
 */
final class AlertAdresseController extends AbstractController
{
    /** Gmail-Filter für die Alerts der drei Portale (erprobt in #248), zum Kopieren in der Anleitung */
    public const string GMAIL_FILTERTEXT = 'from:(jobs-noreply@linkedin.com OR jobalerts-noreply@linkedin.com OR stepstone.de OR indeed.com)';

    public function __construct(
        private readonly AlertAdressen $alertAdressen,
        private readonly NichtErkannteMails $nichtErkannteMails,
    ) {
    }

    #[Route('/einstellungen/alert-adresse/neu', name: 'alert_adresse_neu', methods: ['POST'])]
    public function neuErzeugen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->eingerichtetPruefen();
        $this->csrfPruefen('alert_adresse_neu', $request);

        $adresse = $this->alertAdressen->neuErzeugen($jobsuchender);
        $this->addFlash('erfolg', \sprintf('Deine neue Alert-Adresse ist %s. Die alte gilt nicht mehr; trag die neue überall ein, wo du weiterleitest.', $adresse));

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'alert-adresse'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/einstellungen/nicht-erkannte-mails/{id<\d+>}/loeschen', name: 'nicht_erkannte_mail_loeschen', methods: ['POST'])]
    public function loeschen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->eingerichtetPruefen();
        $this->csrfPruefen('nicht_erkannte_mail_loeschen_'.$id, $request);

        if (!$this->nichtErkannteMails->loeschen($jobsuchender, $id)) {
            throw $this->createNotFoundException();
        }
        $this->addFlash('erfolg', 'Die nicht erkannte Mail ist gelöscht.');

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'nicht-erkannte-mails'], Response::HTTP_SEE_OTHER);
    }

    private function eingerichtetPruefen(): void
    {
        if (!$this->alertAdressen->istEingerichtet()) {
            throw $this->createNotFoundException();
        }
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
