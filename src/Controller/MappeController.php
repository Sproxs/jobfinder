<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\MappeFormat;
use App\Entity\Sichtung;
use App\Form\AnschreibenHochladenType;
use App\Repository\SichtungRepository;
use App\Service\Dokument\DokumentAbgelehnt;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Llm\ServerSchluesselFehlt;
use App\Service\Mappe\Bewerbungsmappe;
use App\Service\Mappe\MappeNichtErstellbar;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Bewerbungsmappe in der Detailansicht eines Treffers (#217, Konzept § 4.11): das fertige Anschreiben als PDF
 * hochladen, ersetzen und löschen, die Mappe als PDF oder ZIP herunterladen. Nur an eigenen Treffern; ein fremder oder
 * unbekannter Treffer ergibt 404, ebenso ein Dokument, das in dieser Mappe nicht zur Wahl steht.
 */
final class MappeController extends AbstractController
{
    private const string OHNE_SCHLUESSEL = 'Das Anschreiben lässt sich gerade nicht hochladen: Auf dem Server ist kein Schlüssel zum Verschlüsseln eingerichtet (LLM_KEY_SCHLUESSEL fehlt). Wende dich an den Admin.';

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Dokumentenablage $ablage,
        private readonly Bewerbungsmappe $mappe,
    ) {
    }

    #[Route('/treffer/{id}/mappe/anschreiben', name: 'mappe_anschreiben_hochladen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function anschreibenHochladen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->ablage->istEingerichtet()) {
            return $this->zurueck($sichtung, 'fehler', self::OHNE_SCHLUESSEL);
        }

        $formular = $this->createForm(AnschreibenHochladenType::class, options: ['belegt' => $this->ablage->belegt($jobsuchender)]);
        $formular->handleRequest($request);
        if (!$formular->isSubmitted() || !$formular->isValid()) {
            $meldungen = [];
            foreach ($formular->getErrors(true) as $fehler) {
                $meldungen[] = $fehler->getMessage();
            }

            return $this->zurueck($sichtung, 'fehler', implode(' ', array_unique($meldungen)) ?: 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.');
        }

        /** @var array{datei: UploadedFile} $daten */
        $daten = $formular->getData();
        $inhalt = file_get_contents($daten['datei']->getPathname());
        if (false === $inhalt) {
            return $this->zurueck($sichtung, 'fehler', 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.');
        }

        $ersetzt = null !== $this->ablage->anschreiben($sichtung);
        try {
            $this->ablage->anschreibenHochladen($sichtung, $inhalt, $daten['datei']->getClientOriginalName());
        } catch (DokumentAbgelehnt $e) {
            return $this->zurueck($sichtung, 'fehler', $e->getMessage());
        } catch (ServerSchluesselFehlt) {
            return $this->zurueck($sichtung, 'fehler', self::OHNE_SCHLUESSEL);
        }

        return $this->zurueck($sichtung, 'erfolg', $ersetzt ? 'Das Anschreiben ist ersetzt.' : 'Das Anschreiben ist hochgeladen.');
    }

    #[Route('/treffer/{id}/mappe/anschreiben/loeschen', name: 'mappe_anschreiben_loeschen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function anschreibenLoeschen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('mappe-anschreiben-loeschen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $anschreiben = $this->ablage->anschreiben($sichtung);
        if (null === $anschreiben) {
            return $this->zurueck($sichtung, 'erfolg', 'Es gibt kein Anschreiben mehr zum Löschen.');
        }
        $this->ablage->loeschen($jobsuchender, $anschreiben->id);

        return $this->zurueck($sichtung, 'erfolg', 'Das Anschreiben ist gelöscht.');
    }

    #[Route('/treffer/{id}/mappe', name: 'mappe_herunterladen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function herunterladen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('mappe-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $format = MappeFormat::tryFrom($request->request->getString('format'))
            ?? throw new BadRequestHttpException('Unbekanntes Format der Mappe.');
        $ids = [];
        foreach ($request->request->all('dokumente') as $dokumentId) {
            if (!\is_string($dokumentId) || !ctype_digit($dokumentId)) {
                throw new BadRequestHttpException('Ungültige Dokument-ID.');
            }
            $ids[] = (int) $dokumentId;
        }

        try {
            $datei = $this->mappe->erstellen($sichtung, $ids, $format);
        } catch (MappeNichtErstellbar $e) {
            return $this->zurueck($sichtung, 'fehler', $e->getMessage());
        } catch (\OutOfBoundsException) {
            throw $this->createNotFoundException('Dokument nicht gefunden.');
        }

        return DateiAntwort::anhang($datei->inhalt, $datei->mimeTyp, $datei->dateiname);
    }

    /**
     * Zurück zum Abschnitt „Bewerbungsmappe“. Die Meldung steht dort (Flash `mappe_erfolg` bzw. `mappe_fehler`), nicht
     * oben auf der Seite, weil der Browser zum Abschnitt springt.
     */
    private function zurueck(Sichtung $sichtung, string $art, string $meldung): RedirectResponse
    {
        $this->addFlash('mappe_'.$art, $meldung);

        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#mappe', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }
}
