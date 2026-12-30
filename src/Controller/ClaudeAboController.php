<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\AnschreibenUeber;
use App\Entity\Jobsuchender;
use App\Service\ClaudeAbo\AboAuftraege;
use App\Service\ClaudeAbo\AboSchluesselverwaltung;
use App\Service\Llm\Prompts;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Einstellung „Anschreiben schreiben über“, Abo-Schlüssel und Anleitung für die geplante Aufgabe im Claude-Abo
 * (Konzept § 4.12, #306). Angezeigt wird der Abschnitt im EinstellungenController. Nur für Konten, für die ein Admin
 * das automatische Bewerben freigegeben hat, sonst 404.
 */
final class ClaudeAboController extends AbstractController
{
    public const string PROMPT = 'claude-abo-aufgabe';

    public function __construct(
        private readonly AboSchluesselverwaltung $schluessel,
        private readonly AboAuftraege $auftraege,
        private readonly Prompts $prompts,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $uhr,
    ) {
    }

    /**
     * Ändert die Einstellung. Wer von einem Abo-Wert weggeht, dessen wartende Aufträge gehen sofort über den API-Key an
     * den Worker; bei „mit Ersatz“ die, die schon 4 Stunden warten. Was schon beim Worker liegt, nimmt beim Ausführen
     * den Weg der neuen Einstellung.
     */
    #[Route('/einstellungen/anschreiben-ueber', name: 'anschreiben_ueber_speichern', methods: ['POST'])]
    public function speichern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigabePruefen($jobsuchender);
        $this->csrfPruefen('anschreiben-ueber', $request);
        $wert = AnschreibenUeber::tryFrom($request->request->getString('anschreiben_ueber'));
        if (null === $wert) {
            $this->addFlash('fehler', 'Wähle einen der drei Wege. Nichts wurde geändert.');
        } else {
            $jobsuchender->anschreibenUeberAendern($wert);
            $this->entityManager->flush();
            $ersetzt = $this->auftraege->ersetzen($this->uhr->now(), $jobsuchender);
            $this->addFlash('erfolg', \sprintf('Anschreiben entstehen jetzt über: %s.', $wert->bezeichnung())
                .($ersetzt > 0 ? \sprintf(' %d wartende Aufträge gehen jetzt über den API-Key.', $ersetzt) : ''));
        }

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'anschreiben-ueber'], Response::HTTP_SEE_OTHER);
    }

    /**
     * Erzeugt einen Abo-Schlüssel und zeigt ihn genau einmal, direkt in der Antwort (nicht in der Sitzung); ein
     * bisheriger wird damit gelöscht.
     */
    #[Route('/einstellungen/claude-abo/schluessel', name: 'abo_schluessel_erzeugen', methods: ['POST'])]
    public function schluesselErzeugen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigabePruefen($jobsuchender);
        $this->csrfPruefen('abo-schluessel', $request);
        $klartext = $this->schluessel->erzeugen($jobsuchender);

        $antwort = $this->anleitung($request, $klartext);
        $antwort->headers->set('Cache-Control', 'no-store');

        return $antwort;
    }

    #[Route('/einstellungen/claude-abo/schluessel/widerrufen', name: 'abo_schluessel_widerrufen', methods: ['POST'])]
    public function schluesselWiderrufen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigabePruefen($jobsuchender);
        $this->csrfPruefen('abo-schluessel-widerrufen', $request);
        $this->addFlash('erfolg', $this->schluessel->widerrufen($jobsuchender)
            ? 'Der Abo-Schlüssel ist widerrufen und gelöscht; die geplante Aufgabe kommt damit nicht mehr herein. Lösch ihn auch in deiner Cloud-Umgebung.'
            : 'Es gab keinen gültigen Abo-Schlüssel.');

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'anschreiben-ueber'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/einstellungen/claude-abo', name: 'claude_abo_anleitung', methods: ['GET'])]
    public function anleitungAnzeigen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigabePruefen($jobsuchender);

        return $this->anleitung($request, null);
    }

    private function anleitung(Request $request, ?string $neuerSchluessel): Response
    {
        $url = $request->getSchemeAndHttpHost();
        $prompt = $this->prompts->laden(self::PROMPT);

        return $this->render('einstellungen/claude_abo.html.twig', [
            'neuer_schluessel' => $neuerSchluessel,
            'jobfinder_url' => $url,
            'jobfinder_host' => $request->getHost(),
            'prompt' => str_replace('{{JOBFINDER_URL}}', $url, $prompt->text),
            'prompt_version' => $prompt->version,
        ]);
    }

    private function freigabePruefen(Jobsuchender $jobsuchender): void
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
