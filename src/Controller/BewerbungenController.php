<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Bewerbungsansicht;
use App\Entity\Jobsuchender;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Repository\SichtungRepository;
use App\Service\AutomatischeBewerbung\AutomatischBewerbenUebersicht;
use App\Service\Bewerbung\Bewerbungstabelle;
use App\Service\Bewerbung\Bewerbungsuebersicht;
use App\Service\Llm\Kalendertag;
use App\Service\Termin\TerminAngaben;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Seite „Bewerbungen“ (#214, Konzept § 4.11): die laufenden Bewerbungen mit Stand, „seit“, nächstem Termin und dem
 * Hinweis auf Funkstille, oben die nächsten Termine über alle Treffer. Der Knopf „Nachfassen“ legt an einem eigenen
 * Treffer einen ganztägigen Termin der Art Nachfassen für heute an; ein fremder oder unbekannter Treffer ergibt 404.
 *
 * Seit #329 zeigt die Seite die Bewerbungen wahlweise als Karten (Standard) oder als Tabelle; die Wahl steht am Konto.
 */
final class BewerbungenController extends AbstractController
{
    public function __construct(
        private readonly Bewerbungsuebersicht $uebersicht,
        private readonly SichtungRepository $sichtungen,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly AutomatischBewerbenUebersicht $automatisch,
        private readonly Bewerbungstabelle $tabelle,
    ) {
    }

    #[Route('/bewerbungen', name: 'bewerbungen', methods: ['GET'])]
    public function liste(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $abgeschlossene = $request->query->getBoolean('abgeschlossene');
        $ansicht = $jobsuchender->getBewerbungsansicht();
        $alsTabelle = Bewerbungsansicht::Tabelle === $ansicht;

        return $this->render('bewerbungen/liste.html.twig', [
            'ansicht' => $ansicht,
            'ansichten' => Bewerbungsansicht::cases(),
            // Karten (#214) oder Tabelle (#329); die jeweils andere wird nicht geladen
            'bewerbungen' => $alsTabelle ? [] : $this->uebersicht->bewerbungen($jobsuchender, $abgeschlossene),
            'abgeschlossene' => $abgeschlossene,
            'tabelle' => $alsTabelle ? $this->tabelle->zeilen($jobsuchender) : [],
            // Häkchen der Tabelle: Abgeschlossene ausblenden (im Browser sofort, ohne JavaScript über diesen Parameter)
            'ohne_abgeschlossene' => $request->query->getBoolean('ohne_abgeschlossene'),
            'naechste_termine' => $this->uebersicht->naechsteTermine($jobsuchender),
            'naechste_termine_tage' => Bewerbungsuebersicht::NAECHSTE_TERMINE_TAGE,
            'funkstille_tage' => $jobsuchender->getFunkstilleTage(),
            // Automatisch bewerben (#304) nur für freigegebene Konten: Aus-Schalter, „Wartet auf dich“, geplant, verschickt
            'automatisch' => $jobsuchender->istAutomatischBewerbenFreigegeben() ? $this->automatisch->fuer($jobsuchender) : null,
        ]);
    }

    /**
     * Schalter „Karten“ / „Tabelle“ (#329, F4): merkt die Ansicht am Konto.
     */
    #[Route('/bewerbungen/ansicht', name: 'bewerbungen_ansicht', methods: ['POST'])]
    public function ansicht(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if (!$this->isCsrfTokenValid('bewerbungen-ansicht', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $ansicht = Bewerbungsansicht::tryFrom($request->request->getString('ansicht'))
            ?? throw new BadRequestHttpException('Unbekannte Ansicht.');

        $jobsuchender->bewerbungsansichtWaehlen($ansicht);
        $this->entityManager->flush();

        return $this->redirectToRoute('bewerbungen', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/treffer/{id}/nachfassen', name: 'treffer_nachfassen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function nachfassen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
        if (!$this->isCsrfTokenValid('treffer-nachfassen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $jetzt = $this->clock->now();
        $angaben = TerminAngaben::neu(TerminArt::Nachfassen);
        $angaben->datum = new \DateTimeImmutable($jetzt->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('Y-m-d'));
        $termin = new Termin($sichtung, $angaben, $jetzt);
        $this->entityManager->persist($termin);
        $this->entityManager->flush();
        $this->addFlash('erfolg', \sprintf('Termin „Nachfassen“ am %s ist bei „%s“ angelegt.', $termin->getDatum()->format('d.m.Y'), $sichtung->getStellenansicht()->getTitel()));

        // Zurück dorthin, wo der Knopf stand: Detailansicht oder Bewerbungsübersicht (mit ihrem Filter)
        if ('detail' === $request->request->getString('ziel')) {
            return $this->redirect($this->generateUrl('treffer_detail', ['id' => $id]).'#termine', Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('bewerbungen', $request->request->getBoolean('abgeschlossene') ? ['abgeschlossene' => 1] : [], Response::HTTP_SEE_OTHER);
    }
}
