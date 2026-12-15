<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Ansprechpartner;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Form\AnsprechpartnerType;
use App\Repository\AnsprechpartnerRepository;
use App\Repository\SichtungRepository;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\AnsprechpartnerNichtEntschluesselbar;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Ansprechpartner an einem Treffer (#213, Konzept § 4.11): anlegen (Formular in der Detailansicht), bearbeiten und
 * löschen. Nur an eigenen Treffern; ein fremder oder unbekannter Treffer oder Ansprechpartner ergibt 404.
 */
final class AnsprechpartnerController extends AbstractController
{
    private const string OHNE_SCHLUESSEL = 'Ansprechpartner lassen sich nicht speichern: Auf dem Server fehlt der Schlüssel für die Verschlüsselung (LLM_KEY_SCHLUESSEL). Wende dich an den Admin.';

    private const string NICHT_ENTSCHLUESSELBAR = 'Dieser Ansprechpartner lässt sich nicht entschlüsseln und deshalb nicht bearbeiten, nur löschen.';

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly AnsprechpartnerRepository $ansprechpartner,
        private readonly Ansprechpartnerverwaltung $verwaltung,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/treffer/{id}/ansprechpartner', name: 'ansprechpartner_anlegen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function anlegen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->verwaltung->istEingerichtet()) {
            $this->addFlash('fehler', self::OHNE_SCHLUESSEL);

            return $this->zurueck($sichtung);
        }
        $angaben = new AnsprechpartnerAngaben();
        $formular = $this->createForm(AnsprechpartnerType::class, $angaben);
        $formular->handleRequest($request);

        if (!$formular->isSubmitted() || !$formular->isValid()) {
            return $this->formularZeigen($sichtung, $formular, null);
        }

        try {
            $this->verwaltung->anlegen($sichtung, $angaben);
        } catch (ServerSchluesselFehlt) {
            $this->addFlash('fehler', self::OHNE_SCHLUESSEL);

            return $this->zurueck($sichtung);
        }
        $this->addFlash('erfolg', \sprintf('Ansprechpartner „%s“ ist angelegt.', trim((string) $angaben->name)));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/ansprechpartner/{ansprechpartner}/bearbeiten', name: 'ansprechpartner_bearbeiten', requirements: ['id' => Requirement::DIGITS, 'ansprechpartner' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    public function bearbeiten(int $id, int $ansprechpartner, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $eintrag = $this->eigenerAnsprechpartner($sichtung, $ansprechpartner);
        try {
            $angaben = $this->verwaltung->angaben($eintrag);
        } catch (AnsprechpartnerNichtEntschluesselbar) {
            $this->addFlash('fehler', self::NICHT_ENTSCHLUESSELBAR);

            return $this->zurueck($sichtung);
        }
        $formular = $this->createForm(AnsprechpartnerType::class, $angaben);
        $formular->handleRequest($request);

        if (!$formular->isSubmitted() || !$formular->isValid()) {
            return $this->formularZeigen($sichtung, $formular, $eintrag);
        }

        try {
            $this->verwaltung->aendern($eintrag, $angaben);
        } catch (ServerSchluesselFehlt) {
            $this->addFlash('fehler', self::OHNE_SCHLUESSEL);

            return $this->zurueck($sichtung);
        }
        $this->addFlash('erfolg', \sprintf('Ansprechpartner „%s“ ist gespeichert.', trim((string) $angaben->name)));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/ansprechpartner/{ansprechpartner}/loeschen', name: 'ansprechpartner_loeschen', requirements: ['id' => Requirement::DIGITS, 'ansprechpartner' => Requirement::DIGITS], methods: ['POST'])]
    public function loeschen(int $id, int $ansprechpartner, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $eintrag = $this->eigenerAnsprechpartner($sichtung, $ansprechpartner);
        if (!$this->isCsrfTokenValid('ansprechpartner-loeschen-'.$ansprechpartner, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $name = $this->verwaltung->eintrag($eintrag)->name;
        $this->entityManager->remove($eintrag);
        $this->entityManager->flush();
        $this->addFlash('erfolg', null === $name ? 'Der Ansprechpartner ist gelöscht.' : \sprintf('Ansprechpartner „%s“ ist gelöscht.', $name));

        return $this->zurueck($sichtung);
    }

    /**
     * @param FormInterface<AnsprechpartnerAngaben> $formular
     */
    private function formularZeigen(Sichtung $sichtung, FormInterface $formular, ?Ansprechpartner $ansprechpartner): Response
    {
        return $this->render('ansprechpartner/formular.html.twig', [
            'sichtung' => $sichtung,
            'stelle' => $sichtung->getStellenansicht(),
            'ansprechpartner' => $ansprechpartner,
            'formular' => $formular,
        ], new Response(status: $formular->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function zurueck(Sichtung $sichtung): RedirectResponse
    {
        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#ansprechpartner', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function eigenerAnsprechpartner(Sichtung $sichtung, int $id): Ansprechpartner
    {
        return $this->ansprechpartner->vonSichtungMitId($sichtung, $id)
            ?? throw $this->createNotFoundException('Ansprechpartner nicht gefunden.');
    }
}
