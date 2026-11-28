<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use App\Form\SuchprofilType;
use App\Repository\SuchprofilRepository;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Suchprofil\SuchprofilBearbeitung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Suchprofile des angemeldeten Jobsuchenden. Fremde Suchprofile gibt es für ihn nicht (404).
 */
#[Route('/suchprofile')]
final class SuchprofilController extends AbstractController
{
    /** Jede gespeicherte Änderung stößt ein neues Sichten an (SuchprofilBearbeitung). */
    private const string NEU_GESICHTET = 'Deine Stellen werden neu gesichtet.';

    public function __construct(
        private readonly SuchprofilRepository $suchprofile,
        private readonly SuchprofilBearbeitung $bearbeitung,
    ) {
    }

    #[Route('', name: 'suchprofile', methods: ['GET'])]
    public function liste(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        return $this->render('suchprofil/liste.html.twig', [
            'suchprofile' => $this->suchprofile->vonJobsuchendem($jobsuchender),
            'jobsuchender' => $jobsuchender,
        ]);
    }

    #[Route('/neu', name: 'suchprofil_anlegen', methods: ['GET', 'POST'])]
    public function anlegen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $formular = $this->createForm(SuchprofilType::class, new SuchprofilAngaben());
        $formular->handleRequest($request);

        if ($formular->isSubmitted() && $formular->isValid()) {
            $suchprofil = $this->bearbeitung->anlegen($jobsuchender, $formular->getData());

            return $this->nachDemSpeichern($suchprofil, 'angelegt');
        }

        return $this->render('suchprofil/formular.html.twig', [
            'formular' => $formular,
            'suchprofil' => null,
        ], new Response(status: $formular->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/bearbeiten', name: 'suchprofil_bearbeiten', requirements: ['id' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    public function bearbeiten(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $suchprofil = $this->eigenes($id, $jobsuchender);

        $formular = $this->createForm(SuchprofilType::class, SuchprofilAngaben::aus($suchprofil));
        $formular->handleRequest($request);

        if ($formular->isSubmitted() && $formular->isValid()) {
            $this->bearbeitung->aendern($suchprofil, $formular->getData());

            return $this->nachDemSpeichern($suchprofil, 'gespeichert');
        }

        return $this->render('suchprofil/formular.html.twig', [
            'formular' => $formular,
            'suchprofil' => $suchprofil,
        ], new Response(status: $formular->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/umschalten', name: 'suchprofil_umschalten', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function umschalten(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $suchprofil = $this->eigenes($id, $jobsuchender);
        $this->csrfPruefen('suchprofil-umschalten-'.$id, $request);

        $this->bearbeitung->umschalten($suchprofil);
        $this->addFlash('erfolg', \sprintf('Das Suchprofil „%s“ ist jetzt %s. %s', $suchprofil->getName(), $suchprofil->istAktiv() ? 'aktiv' : 'inaktiv', self::NEU_GESICHTET));

        return $this->redirectToRoute('suchprofile', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/loeschen', name: 'suchprofil_loeschen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function loeschen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $suchprofil = $this->eigenes($id, $jobsuchender);
        $this->csrfPruefen('suchprofil-loeschen-'.$id, $request);

        $name = $suchprofil->getName();
        $this->bearbeitung->loeschen($suchprofil);
        $this->addFlash('erfolg', \sprintf('Das Suchprofil „%s“ ist gelöscht. %s', $name, self::NEU_GESICHTET));

        return $this->redirectToRoute('suchprofile', status: Response::HTTP_SEE_OTHER);
    }

    private function eigenes(int $id, Jobsuchender $jobsuchender): Suchprofil
    {
        return $this->suchprofile->einesJobsuchenden($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Suchprofil nicht gefunden.');
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }

    private function nachDemSpeichern(Suchprofil $suchprofil, string $wie): Response
    {
        $this->addFlash('erfolg', \sprintf('Das Suchprofil „%s“ ist %s. %s', $suchprofil->getName(), $wie, self::NEU_GESICHTET));

        return $this->redirectToRoute('suchprofile', status: Response::HTTP_SEE_OTHER);
    }
}
