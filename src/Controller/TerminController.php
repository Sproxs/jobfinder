<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Termin;
use App\Form\TerminType;
use App\Repository\SichtungRepository;
use App\Repository\TerminRepository;
use App\Service\Termin\Kalenderdatei;
use App\Service\Termin\TerminAngaben;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Termine an einem Treffer (#212, Konzept § 4.11): anlegen (Formular in der Detailansicht), bearbeiten, löschen und
 * als Kalenderdatei (.ics) herunterladen. Nur an eigenen Treffern; ein fremder oder unbekannter Treffer oder Termin
 * ergibt 404.
 */
final class TerminController extends AbstractController
{
    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly TerminRepository $termine,
        private readonly EntityManagerInterface $entityManager,
        private readonly Kalenderdatei $kalenderdatei,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/treffer/{id}/termine', name: 'termin_anlegen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function anlegen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $angaben = TerminAngaben::neu();
        $formular = $this->createForm(TerminType::class, $angaben);
        $formular->handleRequest($request);

        if (!$formular->isSubmitted() || !$formular->isValid()) {
            return $this->formularZeigen($sichtung, $formular, null);
        }

        $termin = new Termin($sichtung, $angaben, $this->clock->now());
        $this->entityManager->persist($termin);
        $this->entityManager->flush();
        $this->addFlash('erfolg', \sprintf('Termin „%s“ am %s ist angelegt.', $termin->getArt()->bezeichnung(), $termin->getDatum()->format('d.m.Y')));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/termine/{termin}/bearbeiten', name: 'termin_bearbeiten', requirements: ['id' => Requirement::DIGITS, 'termin' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    public function bearbeiten(int $id, int $termin, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $eintrag = $this->eigenerTermin($sichtung, $termin);
        $angaben = TerminAngaben::aus($eintrag);
        $formular = $this->createForm(TerminType::class, $angaben);
        $formular->handleRequest($request);

        if (!$formular->isSubmitted() || !$formular->isValid()) {
            return $this->formularZeigen($sichtung, $formular, $eintrag);
        }

        $eintrag->aendern($angaben, $this->clock->now());
        $this->entityManager->flush();
        $this->addFlash('erfolg', \sprintf('Termin „%s“ am %s ist gespeichert.', $eintrag->getArt()->bezeichnung(), $eintrag->getDatum()->format('d.m.Y')));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/termine/{termin}/loeschen', name: 'termin_loeschen', requirements: ['id' => Requirement::DIGITS, 'termin' => Requirement::DIGITS], methods: ['POST'])]
    public function loeschen(int $id, int $termin, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $eintrag = $this->eigenerTermin($sichtung, $termin);
        if (!$this->isCsrfTokenValid('termin-loeschen-'.$termin, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $this->entityManager->remove($eintrag);
        $this->entityManager->flush();
        $this->addFlash('erfolg', \sprintf('Termin „%s“ am %s ist gelöscht.', $eintrag->getArt()->bezeichnung(), $eintrag->getDatum()->format('d.m.Y')));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/termine/{termin}/kalender.ics', name: 'termin_kalenderdatei', requirements: ['id' => Requirement::DIGITS, 'termin' => Requirement::DIGITS], methods: ['GET'])]
    public function kalenderdatei(int $id, int $termin, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $eintrag = $this->eigenerTermin($this->eigenerTreffer($id, $jobsuchender), $termin);

        return new Response($this->kalenderdatei->erzeugen($eintrag, $this->clock->now()), Response::HTTP_OK, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, Kalenderdatei::dateiname($eintrag)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param FormInterface<TerminAngaben> $formular
     */
    private function formularZeigen(Sichtung $sichtung, FormInterface $formular, ?Termin $termin): Response
    {
        return $this->render('termin/formular.html.twig', [
            'sichtung' => $sichtung,
            'stelle' => $sichtung->getStellenansicht(),
            'termin' => $termin,
            'formular' => $formular,
        ], new Response(status: $formular->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function zurueck(Sichtung $sichtung): RedirectResponse
    {
        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#termine', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function eigenerTermin(Sichtung $sichtung, int $id): Termin
    {
        return $this->termine->vonSichtungMitId($sichtung, $id)
            ?? throw $this->createNotFoundException('Termin nicht gefunden.');
    }
}
