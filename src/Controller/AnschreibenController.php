<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\SichtungRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Llm\ServerSchluesselFehlt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Das Anschreiben in der Detailansicht eines Treffers (Konzept § 4.11, #215, #216): von Hand speichern, einen KI-Entwurf
 * anfordern („Anschreiben entwerfen“, „Neu entwerfen“ mit Rückfrage), per Anweisung überarbeiten lassen („Ändere so:
 * …“), die vorige Fassung wiederherstellen („Rückgängig“) und den Abschnitt allein abrufen, damit die Seite während
 * „wird entworfen“ nachlädt.
 *
 * Fremde und unbekannte Treffer ergeben 404. Gilt ein Sperrgrund (Anschreibenverwaltung::sperrgrund()), schickt ein
 * POST am Knopf vorbei nichts an den Worker. Solange eine automatische Bewerbung vorbereitet wird (§ 4.12, #302),
 * ändert auch Speichern und „Rückgängig“ nichts.
 */
final class AnschreibenController extends AbstractController
{
    /** Höchstlänge eines von Hand gespeicherten Textes in Zeichen */
    private const int MAX_ZEICHEN = 20000;

    /** Höchstlänge der Anweisung zum Überarbeiten in Zeichen (#216) */
    public const int MAX_ZEICHEN_ANWEISUNG = 1000;

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Anschreibenverwaltung $verwaltung,
    ) {
    }

    #[Route('/treffer/{id}/anschreiben', name: 'anschreiben_abschnitt', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function abschnitt(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);

        return $this->render('anschreiben/abschnitt.html.twig', [
            'sichtung' => $sichtung,
            'anschreiben' => $this->verwaltung->stand($sichtung),
        ]);
    }

    #[Route('/treffer/{id}/anschreiben', name: 'anschreiben_speichern', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function speichern(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('anschreiben-speichern-'.$id, $request);

        $stand = $this->verwaltung->stand($sichtung);
        $text = $request->request->getString('text');
        if (!$stand->speicherbar) {
            $this->addFlash('fehler', $stand->entschluesselbar ? Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL : 'Das gespeicherte Anschreiben lässt sich nicht entschlüsseln; es bleibt, wie es ist.');
        } elseif ($stand->vorbereitungLaeuft) {
            $this->addFlash('fehler', Anschreibenverwaltung::VORBEREITUNG_LAEUFT);
        } elseif ($stand->entwurfLaeuft) {
            $this->addFlash('fehler', 'Die KI schreibt gerade am Anschreiben (Entwurf oder Überarbeitung); das Ergebnis ersetzt den Text. Speichere danach noch einmal.');
        } elseif (mb_strlen($text) > self::MAX_ZEICHEN) {
            $this->addFlash('fehler', \sprintf('Das Anschreiben ist länger als %s Zeichen und wurde nicht gespeichert.', number_format(self::MAX_ZEICHEN, 0, ',', '.')));
        } else {
            try {
                $this->verwaltung->speichern($sichtung, $text);
                $this->addFlash('erfolg', 'Anschreiben gespeichert.');
            } catch (ServerSchluesselFehlt) {
                $this->addFlash('fehler', Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);
            }
        }

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/anschreiben/neu-entwerfen', name: 'anschreiben_neu_entwerfen', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function rueckfrage(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);

        return $this->render('anschreiben/neu_entwerfen.html.twig', [
            'sichtung' => $sichtung,
            'anschreiben' => $this->verwaltung->stand($sichtung),
        ]);
    }

    #[Route('/treffer/{id}/anschreiben/entwerfen', name: 'anschreiben_entwerfen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function entwerfen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('anschreiben-entwerfen-'.$id, $request);

        $sperrgrund = $this->verwaltung->sperrgrund($sichtung);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);

            return $this->zurueck($sichtung);
        }
        // Neu entwerfen ersetzt den bisherigen Text: nur nach der Rückfrage
        $stand = $this->verwaltung->stand($sichtung);
        if (($stand->hatText() || !$stand->entschluesselbar) && '1' !== $request->request->getString('ersetzen')) {
            return $this->redirectToRoute('anschreiben_neu_entwerfen', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $this->verwaltung->entwurfAnfordern($sichtung);
        $this->addFlash('erfolg', 'Das Anschreiben wird entworfen. Der Entwurf erscheint hier, sobald er fertig ist.');

        return $this->zurueck($sichtung);
    }

    /**
     * „Überarbeiten“ (#216): ein Knopf im Formular des Textes, damit der Text im Feld mitkommt, auch ungespeichert. Er
     * trägt deshalb dasselbe CSRF-Token wie „Anschreiben speichern“.
     */
    #[Route('/treffer/{id}/anschreiben/ueberarbeiten', name: 'anschreiben_ueberarbeiten', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function ueberarbeiten(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('anschreiben-speichern-'.$id, $request);

        // Zeilenenden wie beim Speichern normalisieren, bevor die Länge geprüft wird: Eine Textarea zählt für
        // maxlength jeden Umbruch als ein Zeichen, schickt ihn aber als \r\n.
        $anweisung = Anschreibenverwaltung::normalisiert($request->request->getString('anweisung'));
        $text = $request->request->has('text') ? $request->request->getString('text') : null;
        $stand = $this->verwaltung->stand($sichtung);
        $sperrgrund = $this->verwaltung->sperrgrund($sichtung);
        $fehler = match (true) {
            null !== $sperrgrund => $sperrgrund,
            !$stand->speicherbar => $stand->entschluesselbar ? Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL : 'Das gespeicherte Anschreiben lässt sich nicht entschlüsseln; es gibt nichts zu überarbeiten.',
            '' === Anschreibenverwaltung::normalisiert($text ?? (string) $stand->text) => Anschreibenverwaltung::OHNE_TEXT,
            null !== $text && mb_strlen($text) > self::MAX_ZEICHEN => \sprintf('Das Anschreiben ist länger als %s Zeichen und wurde nicht überarbeitet.', number_format(self::MAX_ZEICHEN, 0, ',', '.')),
            '' === $anweisung => 'Schreib in „Ändere so“, wie das Anschreiben überarbeitet werden soll.',
            mb_strlen($anweisung) > self::MAX_ZEICHEN_ANWEISUNG => \sprintf('Die Anweisung ist länger als %s Zeichen; kürz sie bitte.', number_format(self::MAX_ZEICHEN_ANWEISUNG, 0, ',', '.')),
            default => null,
        };
        if (null !== $fehler) {
            $this->addFlash('fehler', $fehler);

            return $this->zurueck($sichtung);
        }

        try {
            $this->verwaltung->ueberarbeitenAnfordern($sichtung, $text, $anweisung);
            $this->addFlash('erfolg', 'Das Anschreiben wird überarbeitet. Die neue Fassung erscheint hier, sobald sie fertig ist; die bisherige kannst du dann mit „Rückgängig“ wiederherstellen.');
        } catch (ServerSchluesselFehlt) {
            $this->addFlash('fehler', Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);
        }

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/anschreiben/rueckgaengig', name: 'anschreiben_rueckgaengig', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function rueckgaengig(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('anschreiben-speichern-'.$id, $request);

        $stand = $this->verwaltung->stand($sichtung);
        if ($stand->vorbereitungLaeuft) {
            $this->addFlash('fehler', Anschreibenverwaltung::VORBEREITUNG_LAEUFT);
        } elseif ($stand->entwurfLaeuft) {
            $this->addFlash('fehler', Anschreibenverwaltung::ENTWURF_LAEUFT);
        } elseif (!$stand->speicherbar || !$stand->hatVorigeFassung) {
            $this->addFlash('fehler', 'Es gibt keine vorige Fassung, die sich wiederherstellen ließe.');
        } elseif ($this->verwaltung->rueckgaengig($sichtung)) {
            $this->addFlash('erfolg', 'Die vorige Fassung ist wiederhergestellt. Ein weiteres „Rückgängig“ holt die Fassung davor zurück.');
        }

        return $this->zurueck($sichtung);
    }

    private function zurueck(Sichtung $sichtung): RedirectResponse
    {
        return new RedirectResponse($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#anschreiben', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
