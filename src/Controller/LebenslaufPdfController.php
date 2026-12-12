<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Form\LebenslaufPdfType;
use App\Form\LebenslaufUebernehmenType;
use App\Service\KandidatenprofilBearbeitung;
use App\Service\Lebenslauf\PdfNichtLesbar;
use App\Service\Lebenslauf\PdfOhneText;
use App\Service\Lebenslauf\PdfTextExtraktion;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Lebenslauf als PDF: Text auslesen und auf einer Bestätigungsseite zeigen; erst „Übernehmen“ ersetzt
 * den Lebenslauf im Kandidatenprofil. Die PDF-Datei wird nur gelesen und nie gespeichert.
 */
final class LebenslaufPdfController extends AbstractController
{
    public function __construct(
        private readonly PdfTextExtraktion $extraktion,
        private readonly KandidatenprofilBearbeitung $bearbeitung,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/kandidatenprofil/lebenslauf-pdf', name: 'lebenslauf_pdf_lesen', methods: ['POST'])]
    public function lesen(Request $request): Response
    {
        $upload = $this->createForm(LebenslaufPdfType::class);
        $upload->handleRequest($request);

        if (!$upload->isSubmitted() || !$upload->isValid()) {
            return $this->zurueckMitFehler($this->fehlermeldungen($upload->getErrors(true)) ?: 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.');
        }

        /** @var UploadedFile $pdf */
        $pdf = $upload->get('pdf')->getData();

        try {
            $text = $this->extraktion->extrahieren($pdf->getPathname());
        } catch (PdfOhneText) {
            return $this->zurueckMitFehler('In diesem PDF steht kein auslesbarer Text, vermutlich ist es eingescannt. Dein Lebenslauf bleibt unverändert. Lade ein PDF hoch, das aus einem Textprogramm exportiert wurde, oder kopier den Text in das Feld „Lebenslauf“.');
        } catch (PdfNichtLesbar $e) {
            $this->logger->warning('Lebenslauf-PDF nicht lesbar', ['exception' => $e]);

            return $this->zurueckMitFehler('Das PDF konnte nicht gelesen werden, vielleicht ist es beschädigt oder verschlüsselt. Dein Lebenslauf bleibt unverändert.');
        }

        $bestaetigung = $this->createForm(LebenslaufUebernehmenType::class, ['lebenslauf' => $text], [
            'action' => $this->generateUrl('lebenslauf_uebernehmen'),
        ]);

        return $this->render('kandidatenprofil/lebenslauf_uebernehmen.html.twig', ['formular' => $bestaetigung]);
    }

    #[Route('/kandidatenprofil/lebenslauf-uebernehmen', name: 'lebenslauf_uebernehmen', methods: ['POST'])]
    public function uebernehmen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $bestaetigung = $this->createForm(LebenslaufUebernehmenType::class);
        $bestaetigung->handleRequest($request);

        if ($bestaetigung->isSubmitted() && $bestaetigung->isValid()) {
            /** @var array{lebenslauf: ?string} $daten */
            $daten = $bestaetigung->getData();
            if ($this->bearbeitung->lebenslaufErsetzen($jobsuchender, $daten['lebenslauf'] ?? '')) {
                $this->addFlash('erfolg', 'Der Lebenslauf aus dem PDF ist übernommen.');
            } else {
                $this->addFlash('fehler', 'Der Lebenslauf aus dem PDF ist nicht übernommen. Dein Lebenslauf bleibt unverändert.');
            }

            return $this->redirectToRoute('kandidatenprofil', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('kandidatenprofil/lebenslauf_uebernehmen.html.twig', [
            'formular' => $bestaetigung,
        ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function zurueckMitFehler(string $meldung): Response
    {
        $this->addFlash('fehler', $meldung);

        return $this->redirectToRoute('kandidatenprofil', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * @param iterable<FormError> $fehler
     */
    private function fehlermeldungen(iterable $fehler): string
    {
        $meldungen = [];
        foreach ($fehler as $einzelner) {
            $meldungen[] = $einzelner->getMessage();
        }

        return implode(' ', array_unique($meldungen));
    }
}
