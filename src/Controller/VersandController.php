<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Versandmodus;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Schalter für den Versand automatischer Bewerbungen in den Einstellungen (Konzept § 4.12, #303): Aus (Standard),
 * Probelauf, Echt. „Echt“ fragt vorher auf einer eigenen Seite nach (auch ohne JavaScript) und nennt, wie viele
 * Bewerbungen aus dem Probelauf nachgeholt werden und, gesondert, wie viele im Probelauf bearbeitete stattdessen warten.
 * „Aus“ wirkt sofort, auch auf schon versandfertige Bewerbungen und mitten in einem Lauf.
 *
 * Nur für Konten, für die ein Admin das automatische Bewerben freigegeben hat; sonst 404.
 */
final class VersandController extends AbstractController
{
    public function __construct(
        private readonly AutomatischeBewerbungVersand $versand,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $uhr,
    ) {
    }

    #[Route('/einstellungen/versand', name: 'versand_schalten', methods: ['POST'])]
    public function schalten(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigegeben($jobsuchender);
        if (!$this->isCsrfTokenValid('versand', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $modus = Versandmodus::tryFrom($request->request->getString('versand'));
        if (null === $modus) {
            $this->addFlash('fehler', 'Wähle Aus, Probelauf oder Echt.');

            return $this->zurueck();
        }
        if (Versandmodus::Echt === $modus && Versandmodus::Echt !== $jobsuchender->getVersand()) {
            // Erst nachfragen
            return $this->redirectToRoute('versand_echt', status: Response::HTTP_SEE_OTHER);
        }

        $jobsuchender->versandSchalten($modus, $this->uhr->now());
        $this->entityManager->flush();
        $this->addFlash('erfolg', match ($modus) {
            Versandmodus::Aus => 'Der Versand ist aus. Es geht keine Bewerbung mehr raus, auch keine schon versandfertige.',
            Versandmodus::Probelauf => 'Probelauf: Jede Bewerbung geht samt Anhang an deine eigene Adresse, an keine Firma.',
            Versandmodus::Echt => 'Der Versand bleibt auf „Echt“.',
        });

        return $this->zurueck();
    }

    #[Route('/einstellungen/versand/echt', name: 'versand_echt', methods: ['GET'])]
    public function echtNachfragen(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigegeben($jobsuchender);
        if (Versandmodus::Echt === $jobsuchender->getVersand()) {
            return $this->zurueck();
        }

        return $this->render('einstellungen/versand_echt.html.twig', [
            'nachzuholende' => $this->versand->nachzuholende($jobsuchender),
            'versandfertige' => $this->versand->versandfertigeNieImProbelauf($jobsuchender),
            'bearbeitete' => $this->versand->imProbelaufBearbeitete($jobsuchender),
            'tagesgrenze' => AutomatischeBewerbungVersand::TAGESGRENZE,
            'versand' => $jobsuchender->getVersand(),
        ]);
    }

    #[Route('/einstellungen/versand/echt', name: 'versand_echt_bestaetigen', methods: ['POST'])]
    public function echtBestaetigen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigegeben($jobsuchender);
        if (!$this->isCsrfTokenValid('versand-echt', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        if (Versandmodus::Echt !== $jobsuchender->getVersand()) {
            $nachzuholende = $this->versand->nachzuholende($jobsuchender);
            $versandfertige = $this->versand->versandfertigeNieImProbelauf($jobsuchender);
            $jobsuchender->versandSchalten(Versandmodus::Echt, $this->uhr->now());
            $this->entityManager->flush();
            $this->addFlash('erfolg', self::meldungEcht($nachzuholende, $versandfertige));
        }

        return $this->zurueck();
    }

    private static function meldungEcht(int $nachzuholende, int $versandfertige): string
    {
        $auch = array_filter([
            $nachzuholende > 0 ? \sprintf('%d aus dem Probelauf', $nachzuholende) : null,
            $versandfertige > 0 ? \sprintf(1 === $versandfertige ? '%d versandfertige, die mit ihrem jetzigen Text noch nicht im Probelauf an dich ging' : '%d versandfertige, die mit ihrem jetzigen Text noch nicht im Probelauf an dich gingen', $versandfertige) : null,
        ]);

        return [] === $auch
            ? 'Der Versand steht auf „Echt“: Bewerbungen gehen ab jetzt an die Firmen.'
            : \sprintf('Der Versand steht auf „Echt“: Bewerbungen gehen ab jetzt an die Firmen, auch %s, nach und nach.', implode(' und ', $auch));
    }

    private function zurueck(): Response
    {
        return $this->redirectToRoute('einstellungen', ['_fragment' => 'versand'], Response::HTTP_SEE_OTHER);
    }

    private function freigegeben(Jobsuchender $jobsuchender): void
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }
    }
}
