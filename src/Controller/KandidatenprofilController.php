<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Form\KandidatenprofilType;
use App\Form\LebenslaufPdfType;
use App\Service\KandidatenprofilBearbeitung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Kandidatenprofil und Wohnort des angemeldeten Jobsuchenden. Die Route kennt keine ID:
 * Jeder sieht und bearbeitet nur sein eigenes Profil.
 */
final class KandidatenprofilController extends AbstractController
{
    public function __construct(private readonly KandidatenprofilBearbeitung $bearbeitung)
    {
    }

    #[Route('/kandidatenprofil', name: 'kandidatenprofil', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $profil = $this->bearbeitung->laden($jobsuchender);
        $sperre = $this->bearbeitung->sperre($jobsuchender);

        // Mit einer Sperre sind Lebenslauf und Prioritäten nur lesbar; das Formular übernimmt dann nichts für sie.
        $formular = $this->createForm(KandidatenprofilType::class, [
            'lebenslauf' => $profil?->getLebenslauf() ?? '',
            'prioritaeten' => $profil?->getPrioritaeten() ?? '',
            'musteranschreiben' => $profil?->getMusteranschreiben() ?? '',
            'wohnort' => $jobsuchender->getWohnortLabel() ?? '',
        ], ['inhalt_gesperrt' => null !== $sperre]);
        $formular->handleRequest($request);

        if ($formular->isSubmitted() && $formular->isValid()) {
            /** @var array{lebenslauf: ?string, prioritaeten: ?string, musteranschreiben: ?string, wohnort: ?string} $daten */
            $daten = $formular->getData();

            $gespeichert = $this->bearbeitung->speichern(
                $jobsuchender,
                $daten['lebenslauf'] ?? '',
                $daten['prioritaeten'] ?? '',
                $daten['wohnort'] ?? '',
                $daten['musteranschreiben'] ?? '',
            );

            if ($gespeichert->inhaltGespeichert) {
                $this->addFlash('erfolg', $gespeichert->wohnortGeaendert
                    ? 'Das Kandidatenprofil ist gespeichert. Weil sich der Wohnort geändert hat, werden deine Stellen neu gesichtet.'
                    : 'Das Kandidatenprofil ist gespeichert.');
            } else {
                $this->addFlash('erfolg', $gespeichert->wohnortGeaendert
                    ? 'Der Wohnort ist gespeichert, deine Stellen werden neu gesichtet. Lebenslauf und Prioritäten sind unverändert.'
                    : 'Der Wohnort ist gespeichert. Lebenslauf und Prioritäten sind unverändert.');
            }
            if (true === $gespeichert->wohnort?->istFehler) {
                $this->addFlash('fehler', 'Der Wohnort konnte gerade nicht aufgelöst werden, weil der Ortsdienst nicht erreichbar oder ausgelastet war. Speichere später noch einmal.');
            }

            return $this->redirectToRoute('kandidatenprofil', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('kandidatenprofil/bearbeiten.html.twig', [
            'formular' => $formular,
            'pdfFormular' => $this->createForm(LebenslaufPdfType::class, options: [
                'action' => $this->generateUrl('lebenslauf_pdf_lesen'),
            ]),
            'profil' => $profil,
            'sperre' => $sperre,
            'jobsuchender' => $jobsuchender,
        ], new Response(status: $formular->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
