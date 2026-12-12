<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\JobsuchenderRepository;
use App\Security\UnbestaetigtesKontoListener;
use App\Service\Konto\Bestaetigung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Bestätigungslink aus der Mail und „Mail erneut senden“ (Konzept § 4.1, ADR 0007 E2).
 */
final class BestaetigungController extends AbstractController
{
    public function __construct(
        private readonly Bestaetigung $bestaetigung,
        private readonly JobsuchenderRepository $jobsuchende,
        private readonly RateLimiterFactoryInterface $bestaetigungErneutSendenLimiter,
    ) {
    }

    /**
     * Der Link aus der Bestätigungsmail. Danach ist das Konto bestätigt; angemeldet wird hier niemand.
     */
    #[Route('/registrieren/bestaetigen/{token}', name: 'registrieren_bestaetigen', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function bestaetigen(string $token): Response
    {
        if (!$this->bestaetigung->einloesen($token)) {
            return $this->render('registrierung/link_ungueltig.html.twig', response: new Response(status: Response::HTTP_GONE));
        }

        $this->addFlash('erfolg', 'Deine E-Mail-Adresse ist bestätigt. Du kannst dich jetzt anmelden.');

        return $this->redirectToRoute('anmelden');
    }

    /**
     * „Mail erneut senden“ von der Anmeldeseite. Erlaubt ist das nur in der Sitzung, in der die Anmeldung mit
     * dem richtigen Passwort am unbestätigten Konto gescheitert ist (UnbestaetigtesKontoListener).
     */
    #[Route('/registrieren/erneut-senden', name: 'registrieren_erneut_senden', methods: ['POST'])]
    public function erneutSenden(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('bestaetigung_erneut_senden', $request->request->getString('_token'))) {
            // Kein AccessDeniedException: Die Firewall leitete Unangemeldete damit zur Anmeldung weiter.
            throw new AccessDeniedHttpException('Ungültiges CSRF-Token.');
        }

        $id = $request->getSession()->get(UnbestaetigtesKontoListener::SESSION_KONTO);
        $jobsuchender = \is_int($id) ? $this->jobsuchende->find($id) : null;
        if (null === $jobsuchender) {
            return $this->redirectToRoute('anmelden');
        }

        if (!$this->bestaetigungErneutSendenLimiter->create('jobsuchender-'.$id)->consume()->isAccepted()) {
            return $this->render('registrierung/erneut_senden_gedrosselt.html.twig', response: new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
        }

        // Weiterleitung statt eigener Seite: Turbo zeigt die Antwort auf ein abgeschicktes Formular nur nach einer
        // Weiterleitung oder bei einem Fehlerstatus an.
        if ($this->bestaetigung->erneutSenden($jobsuchender)) {
            $this->addFlash('erfolg', \sprintf('Wir haben dir die Bestätigungsmail erneut gesendet. Der neue Link gilt %d Stunden; ältere Links gelten nicht mehr.', Bestaetigung::GUELTIG_STUNDEN));
        } else {
            $this->addFlash('fehler', 'Es wurde keine Mail gesendet: Dein Konto ist schon bestätigt oder der letzte Bestätigungslink ist abgelaufen. Im zweiten Fall registriere dich bitte erneut.');
        }

        return $this->redirectToRoute('anmelden');
    }
}
