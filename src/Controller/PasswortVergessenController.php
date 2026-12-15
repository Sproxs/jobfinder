<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Security\PasswortRegeln;
use App\Service\Konto\PasswortZuruecksetzung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * „Passwort vergessen?“ von der Anmeldeseite und der Link aus der Mail (Konzept § 4.1, ADR 0007 E3). Alle Seiten
 * hier sind ohne Anmeldung erreichbar.
 */
final class PasswortVergessenController extends AbstractController
{
    private const string TOKEN = '[A-Za-z0-9_-]+';

    /** Sitzungsschlüssel für die eingegebene Adresse, die die Seite „gesendet“ einmal anzeigt. */
    private const string SITZUNG_EMAIL = 'passwort_vergessen_email';

    public function __construct(
        private readonly PasswortZuruecksetzung $zuruecksetzung,
        private readonly ValidatorInterface $validator,
        private readonly RateLimiterFactoryInterface $passwortVergessenIpLimiter,
        private readonly RateLimiterFactoryInterface $passwortVergessenAdresseLimiter,
    ) {
    }

    /**
     * Fragt nach der Adresse. Die Antwort auf eine Anfrage ist für jede Adresse dieselbe, egal ob es dazu ein
     * Konto gibt: Weiterleitung auf die Seite „gesendet“. Auch die Drosseln zählen jede Anfrage, mit und ohne Konto.
     */
    #[Route('/passwort-vergessen', name: 'passwort_vergessen', methods: ['GET', 'POST'])]
    public function anfragen(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return $this->render('passwort/vergessen.html.twig', ['email' => '', 'fehler' => null]);
        }

        $this->csrfPruefen('passwort-vergessen', $request);

        $email = Jobsuchender::normalisiereEmail($request->request->getString('email'));
        $verstoesse = $this->validator->validate($email, [
            new Assert\NotBlank(message: 'Bitte eine gültige E-Mail-Adresse angeben.'),
            new Assert\Email(message: 'Bitte eine gültige E-Mail-Adresse angeben.'),
            new Assert\Length(max: 180, maxMessage: 'Bitte eine gültige E-Mail-Adresse angeben.'),
        ]);
        if (\count($verstoesse) > 0) {
            return $this->render('passwort/vergessen.html.twig', [
                'email' => $request->request->getString('email'),
                'fehler' => (string) $verstoesse->get(0)->getMessage(),
            ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        // Erst die Drossel je IP, dann die je Adresse: Wer von einem Anschluss viele Adressen durchprobiert,
        // verbraucht so nicht die Anfragen der Inhaber dieser Adressen.
        if (!$this->passwortVergessenIpLimiter->create($request->getClientIp() ?? 'unbekannt')->consume()->isAccepted()
            || !$this->passwortVergessenAdresseLimiter->create(hash('sha256', $email))->consume()->isAccepted()
        ) {
            return $this->render('passwort/gedrosselt.html.twig', response: new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
        }

        $this->zuruecksetzung->anfragen($email);

        // Die Seite „gesendet“ nennt die eingegebene Adresse, damit ein Tippfehler auffällt. Das verrät nichts:
        // Es ist die Adresse, die der Besucher selbst eingegeben hat, mit oder ohne Konto.
        $request->getSession()->set(self::SITZUNG_EMAIL, $email);

        // Weiterleitung statt eigener Seite: Turbo zeigt die Antwort auf ein abgeschicktes Formular nur nach einer
        // Weiterleitung oder bei einem Fehlerstatus an.
        return $this->redirectToRoute('passwort_vergessen_gesendet');
    }

    /**
     * Nach der Anfrage: derselbe Hinweis für jede Adresse, mit der eingegebenen Adresse. Die Adresse bleibt nur bis
     * zu diesem Aufruf in der Sitzung; beim erneuten Laden steht der allgemeine Text.
     */
    #[Route('/passwort-vergessen/gesendet', name: 'passwort_vergessen_gesendet', methods: ['GET'])]
    public function gesendet(Request $request): Response
    {
        $email = $request->hasSession() ? $request->getSession()->remove(self::SITZUNG_EMAIL) : null;

        return $this->render('passwort/gesendet.html.twig', ['email' => \is_string($email) ? $email : null]);
    }

    /**
     * Der Link aus der Mail zeigt das Formular für das neue Passwort. Der Abruf ändert nichts und verbraucht den
     * Link nicht, auch nicht, wenn ihn der Link-Scanner eines Postfachs vorab öffnet.
     */
    #[Route('/passwort-zuruecksetzen/{token}', name: 'passwort_zuruecksetzen', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function formular(string $token): Response
    {
        if (!$this->zuruecksetzung->istEinloesbar($token)) {
            return $this->linkUngueltig();
        }

        return $this->render('passwort/zuruecksetzen.html.twig', ['token' => $token, 'fehler' => [], 'mindestlaenge' => PasswortRegeln::MINDESTLAENGE]);
    }

    /**
     * Setzt das neue Passwort. Danach ist niemand angemeldet; bestehende Sitzungen des Kontos sind ungültig.
     */
    #[Route('/passwort-zuruecksetzen/{token}', name: 'passwort_zuruecksetzen_speichern', requirements: ['token' => self::TOKEN], methods: ['POST'])]
    public function speichern(string $token, Request $request): Response
    {
        $this->csrfPruefen('passwort-zuruecksetzen', $request);

        if (!$this->zuruecksetzung->istEinloesbar($token)) {
            return $this->linkUngueltig();
        }

        $passwort = $request->request->getString('passwort');
        $fehler = [];
        foreach ($this->validator->validate($passwort, PasswortRegeln::constraints()) as $verstoss) {
            $fehler[] = (string) $verstoss->getMessage();
        }
        if ([] === $fehler && $passwort !== $request->request->getString('passwort_wiederholung')) {
            $fehler[] = 'Die Passwörter stimmen nicht überein.';
        }
        if ([] !== $fehler) {
            return $this->render('passwort/zuruecksetzen.html.twig', ['token' => $token, 'fehler' => $fehler, 'mindestlaenge' => PasswortRegeln::MINDESTLAENGE], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        if (!$this->zuruecksetzung->einloesen($token, $passwort)) {
            return $this->linkUngueltig();
        }

        $this->addFlash('erfolg', 'Dein Passwort ist geändert. Du kannst dich jetzt mit dem neuen Passwort anmelden; auf allen Geräten bist du abgemeldet.');

        return $this->redirectToRoute('anmelden');
    }

    private function linkUngueltig(): Response
    {
        return $this->render('passwort/link_ungueltig.html.twig', response: new Response(status: Response::HTTP_GONE));
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            // Kein AccessDeniedException: Die Firewall leitete Unangemeldete damit zur Anmeldung weiter.
            throw new AccessDeniedHttpException('Ungültiges CSRF-Token.');
        }
    }
}
