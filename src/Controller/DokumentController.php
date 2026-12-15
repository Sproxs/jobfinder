<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Form\DokumentHochladenType;
use App\Service\Dokument\DokumentAbgelehnt;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Dokument\DokumentNichtEntschluesselbar;
use App\Service\Llm\ServerSchluesselFehlt;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Seite „Unterlagen“ (#211, Konzept § 4.11): die Dokumentenablage des Jobsuchenden. Hochladen, herunterladen und
 * löschen (mit Rückfrage) nur für eigene Dokumente; eine fremde oder unbekannte ID ergibt 404.
 */
final class DokumentController extends AbstractController
{
    public function __construct(
        private readonly Dokumentenablage $ablage,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/unterlagen', name: 'unterlagen', methods: ['GET'])]
    public function liste(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $eingerichtet = $this->ablage->istEingerichtet();
        $belegt = $this->ablage->belegt($jobsuchender);

        return $this->render('dokument/liste.html.twig', [
            'dokumente' => $this->ablage->liste($jobsuchender),
            'belegt' => $belegt,
            'max_konto' => Dokumentenablage::MAX_KONTO,
            'max_datei' => Dokumentenablage::MAX_DATEI,
            'meldung_zu_gross' => Dokumentenablage::meldungZuGross($belegt),
            'eingerichtet' => $eingerichtet,
            'formular' => $eingerichtet ? $this->createForm(DokumentHochladenType::class, ['art' => DokumentArt::Zeugnis], ['action' => $this->generateUrl('unterlagen_hochladen'), 'belegt' => $belegt]) : null,
        ]);
    }

    #[Route('/unterlagen', name: 'unterlagen_hochladen', methods: ['POST'])]
    public function hochladen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if (!$this->ablage->istEingerichtet()) {
            return $this->zurueck('fehler', 'Unterlagen lassen sich gerade nicht hochladen: Auf dem Server ist kein Schlüssel zum Verschlüsseln eingerichtet (LLM_KEY_SCHLUESSEL fehlt). Wende dich an den Admin.');
        }

        $formular = $this->createForm(DokumentHochladenType::class, options: ['belegt' => $this->ablage->belegt($jobsuchender)]);
        $formular->handleRequest($request);
        if (!$formular->isSubmitted() || !$formular->isValid()) {
            $meldungen = [];
            foreach ($formular->getErrors(true) as $fehler) {
                $meldungen[] = $fehler->getMessage();
            }

            return $this->zurueck('fehler', implode(' ', array_unique($meldungen)) ?: 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.');
        }

        /** @var array{datei: UploadedFile, art: DokumentArt, titel: ?string, standard: bool} $daten */
        $daten = $formular->getData();
        $inhalt = file_get_contents($daten['datei']->getPathname());
        if (false === $inhalt) {
            return $this->zurueck('fehler', 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.');
        }

        try {
            $id = $this->ablage->hochladen($jobsuchender, $inhalt, $daten['datei']->getClientOriginalName(), $daten['art'], $daten['titel'] ?? '', $daten['standard']);
        } catch (DokumentAbgelehnt $e) {
            return $this->zurueck('fehler', $e->getMessage());
        } catch (ServerSchluesselFehlt) {
            return $this->zurueck('fehler', 'Unterlagen lassen sich gerade nicht hochladen: Auf dem Server ist kein Schlüssel zum Verschlüsseln eingerichtet (LLM_KEY_SCHLUESSEL fehlt). Wende dich an den Admin.');
        }

        $name = $this->ablage->eintrag($jobsuchender, $id)?->name;

        return $this->zurueck('erfolg', null === $name ? 'Das Dokument ist hochgeladen.' : \sprintf('„%s“ ist hochgeladen.', $name));
    }

    #[Route('/unterlagen/{id}', name: 'unterlagen_datei', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function datei(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        try {
            $datei = $this->ablage->datei($jobsuchender, $id);
        } catch (DokumentNichtEntschluesselbar $e) {
            $this->logger->warning('Dokument {dokument} lässt sich nicht entschlüsseln: {grund}', ['dokument' => $id, 'grund' => $e->getMessage()]);

            return $this->zurueck('fehler', 'Dieses Dokument lässt sich nicht entschlüsseln, vermutlich wurde der Schlüssel auf dem Server geändert. Du kannst es nur löschen und neu hochladen.');
        }
        if (null === $datei) {
            throw $this->createNotFoundException();
        }

        return new Response($datei->inhalt, Response::HTTP_OK, [
            'Content-Type' => $datei->mimeTyp,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $datei->dateiname, self::ascii($datei->dateiname)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[Route('/unterlagen/{id}/loeschen', name: 'unterlagen_loeschen', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function rueckfrage(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $eintrag = $this->ablage->eintrag($jobsuchender, $id) ?? throw $this->createNotFoundException();

        return $this->render('dokument/loeschen.html.twig', ['dokument' => $eintrag]);
    }

    #[Route('/unterlagen/{id}/loeschen', name: 'unterlagen_loeschen_bestaetigen', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function loeschen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $eintrag = $this->ablage->eintrag($jobsuchender, $id) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('dokument-loeschen-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $this->ablage->loeschen($jobsuchender, $id);

        return $this->zurueck('erfolg', null === $eintrag->name ? 'Das Dokument ist gelöscht.' : \sprintf('„%s“ ist gelöscht.', $eintrag->name));
    }

    private function zurueck(string $art, string $meldung): Response
    {
        $this->addFlash($art, $meldung);

        return $this->redirectToRoute('unterlagen', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Ersatzname für alte Browser: nur druckbares ASCII, ohne Anführungszeichen, Prozent und Schrägstriche.
     */
    private static function ascii(string $dateiname): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]|["%\/\\\\]/', '_', $dateiname);

        return '' === trim($ascii, '_ ') ? 'dokument' : $ascii;
    }
}
