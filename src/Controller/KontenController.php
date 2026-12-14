<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Repository\JobsuchenderRepository;
use App\Service\KiFreigabe\FremdeKiFreigabe;
use App\Service\KiFreigabe\GleichzeitigeKiFreigabe;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\KiFreigabe\KiFreigabeSchaltung;
use App\Service\Konto\KontenlisteAbfrage;
use App\Service\Status\LlmVerbrauchsabfrage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Kontenliste, nur für Admins wie die Statusseite (#195, Konzept § 4.7, ADR 0007 E4): bestätigte Konten außerhalb der
 * Löschfrist mit Zustand des API-Keys, LLM-Calls und „zuletzt aktiv“. Dazu je Konto der Schalter „KI-Freigabe“ mit
 * Tageslimit (#196, ADR 0008): POST mit CSRF-Token (ungültig → 403). Für das eigene Konto gibt es keinen Schalter, und
 * ein Admin ändert nur seine eigenen Freigaben.
 */
#[IsGranted('ROLE_ADMIN')]
final class KontenController extends AbstractController
{
    /** Größter Wert der Spalte ki_freigabe.tageslimit (INT) */
    private const int TAGESLIMIT_HOECHSTENS = 2147483647;

    public function __construct(
        private readonly KontenlisteAbfrage $kontenliste,
        private readonly KiFreigaben $kiFreigaben,
        private readonly JobsuchenderRepository $jobsuchende,
    ) {
    }

    #[Route('/konten', name: 'konten', methods: ['GET'])]
    public function liste(#[CurrentUser] Jobsuchender $admin): Response
    {
        return $this->render('konten/liste.html.twig', [
            'konten' => $this->kontenliste->abfragen($admin),
            'llm_tage' => LlmVerbrauchsabfrage::TAGE,
            'standard_tageslimit' => $this->kiFreigaben->standardTageslimit(),
        ]);
    }

    #[Route('/konten/{id}/ki-freigabe', name: 'konten_ki_freigabe', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function kiFreigabeSchalten(int $id, Request $request, #[CurrentUser] Jobsuchender $admin): Response
    {
        if (!$this->isCsrfTokenValid('ki-freigabe-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $jobsuchender = $this->jobsuchende->find($id);
        if (null === $jobsuchender || !$jobsuchender->istBestaetigt() || $jobsuchender->istInLoeschfrist()) {
            throw $this->createNotFoundException('Dieses Konto gibt es nicht.');
        }
        if ($jobsuchender->getId() === $admin->getId()) {
            throw $this->createAccessDeniedException('Für das eigene Konto gibt es keine KI-Freigabe.');
        }

        $an = '1' === $request->request->get('an');
        $eingabe = trim($request->request->getString('tageslimit'));
        $tageslimit = '' === $eingabe ? $this->kiFreigaben->standardTageslimit() : (1 === preg_match('/^\d{1,10}$/', $eingabe) ? (int) $eingabe : -1);
        if ($an && ($tageslimit < 0 || $tageslimit > self::TAGESLIMIT_HOECHSTENS)) {
            $this->addFlash('fehler', 'Das Tageslimit ist eine ganze Zahl ab 0. Nichts geändert.');

            return $this->zurListe($id);
        }

        try {
            $schaltung = $this->kiFreigaben->schalten($admin, $jobsuchender, $an, max(0, $tageslimit));
        } catch (FremdeKiFreigabe $fehler) {
            throw $this->createAccessDeniedException($fehler->getMessage());
        } catch (GleichzeitigeKiFreigabe $fehler) {
            $this->addFlash('fehler', $fehler->getMessage());

            return $this->zurListe($id);
        }

        $email = $jobsuchender->getEmail();
        $ohneMail = ' Der Mailversand ist nicht eingerichtet, deshalb ging keine Mail an den Jobsuchenden raus.';
        match ($schaltung->art) {
            KiFreigabeSchaltung::ERTEILT => $this->addFlash('erfolg', \sprintf('KI-Freigabe für %s erteilt (Tageslimit %d). Sie wirkt, sobald der Jobsuchende zustimmt.', $email, $tageslimit)
                .($schaltung->mailVerschickt ? ' Eine Mail mit dem Link zur Zustimmung ist unterwegs.' : $ohneMail)),
            KiFreigabeSchaltung::GEAENDERT => $this->addFlash('erfolg', \sprintf('Tageslimit der KI-Freigabe für %s ist jetzt %d.', $email, $tageslimit)),
            KiFreigabeSchaltung::AUSGESCHALTET => $this->addFlash('erfolg', \sprintf('KI-Freigabe für %s ausgeschaltet; über deinen Key finden für das Konto keine Calls mehr statt.', $email)
                .($schaltung->mailVerschickt ? ' Der Jobsuchende bekommt eine kurze Mail.' : $ohneMail)),
            default => $this->addFlash('erfolg', \sprintf('Für %s gab es keine KI-Freigabe; nichts geändert.', $email)),
        };

        return $this->zurListe($id);
    }

    private function zurListe(int $id): Response
    {
        return $this->redirectToRoute('konten', ['_fragment' => 'konto-'.$id], Response::HTTP_SEE_OTHER);
    }
}
