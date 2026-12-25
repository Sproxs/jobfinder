<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Tagesmail\TagesmailAbbestellung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tagesmail ohne Anmeldung abbestellen (#262, Konzept § 4.8). Der Link aus der Mail zeigt nur eine Seite mit einem
 * Knopf; erst der Knopf schaltet aus, denn Postfächer lassen Links in Mails von Scannern vorab öffnen.
 *
 * Der POST braucht kein CSRF-Token: Mailprogramme schicken ihn nach RFC 8058 (`List-Unsubscribe-Post`) ohne Cookie
 * und ohne Formular. Die Signatur im Link schützt ihn, wie sonst das CSRF-Token. Beide Seiten zeigen keine Daten des
 * Kontos und melden nicht an; ein ungültiger Link und ein gelöschtes Konto ergeben dieselbe Fehlerseite.
 */
final class TagesmailAbbestellenController extends AbstractController
{
    /** Zeichen, die der Link enthalten darf; geprüft wird er erst in TagesmailAbbestellung */
    private const string TOKEN = '[A-Za-z0-9._-]+';

    public function __construct(private readonly TagesmailAbbestellung $abbestellung)
    {
    }

    #[Route('/tagesmail-abbestellen/{token}', name: 'tagesmail_abbestellen', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function seite(string $token): Response
    {
        if (!$this->abbestellung->istGueltig($token)) {
            return $this->linkUngueltig();
        }

        return $this->render('tagesmail_abbestellen/seite.html.twig', ['token' => $token]);
    }

    #[Route('/tagesmail-abbestellen/{token}', name: 'tagesmail_abbestellen_ausfuehren', requirements: ['token' => self::TOKEN], methods: ['POST'])]
    public function abbestellen(string $token): Response
    {
        if (!$this->abbestellung->abbestellen($token)) {
            return $this->linkUngueltig();
        }

        return $this->render('tagesmail_abbestellen/abbestellt.html.twig');
    }

    private function linkUngueltig(): Response
    {
        return $this->render('tagesmail_abbestellen/link_ungueltig.html.twig', response: new Response(status: Response::HTTP_NOT_FOUND));
    }
}
