<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Service\Konto\Kontoloeschung;
use App\Service\Konto\LetzterAdmin;
use App\Service\Konto\MailversandFehlt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * „Konto löschen“ aus den Einstellungen mit Rückfrage und Passwort sowie der Link „Löschung abbrechen“ aus der Mail
 * (Konzept § 4.1, ADR 0007 E5). Die Rückfrage braucht eine Anmeldung; die Seite nach dem Antrag und der Link aus der
 * Mail sind ohne Anmeldung erreichbar, denn in der Löschfrist kann sich niemand anmelden.
 */
final class KontoLoeschenController extends AbstractController
{
    private const string TOKEN = '[A-Za-z0-9_-]+';

    public function __construct(
        private readonly Kontoloeschung $loeschung,
        private readonly Security $security,
    ) {
    }

    /**
     * Die Rückfrage: sagt, was mit dem Antrag geschieht, und fragt nach dem Passwort.
     */
    #[Route('/einstellungen/konto-loeschen', name: 'konto_loeschen', methods: ['GET'])]
    public function rueckfrage(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        return $this->rueckfrageZeigen($jobsuchender, null);
    }

    /**
     * Der Löschantrag. Danach ist niemand mehr angemeldet, auch nicht in dieser Sitzung.
     */
    #[Route('/einstellungen/konto-loeschen', name: 'konto_loeschen_beantragen', methods: ['POST'])]
    public function beantragen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if (!$this->isCsrfTokenValid('konto-loeschen', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        try {
            $beantragt = $this->loeschung->beantragen($jobsuchender, $request->request->getString('passwort'));
        } catch (LetzterAdmin|MailversandFehlt) {
            return $this->rueckfrageZeigen($jobsuchender, null, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$beantragt) {
            return $this->rueckfrageZeigen($jobsuchender, 'Das Passwort stimmt nicht. Nichts geändert.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Diese Sitzung endet sofort; die übrigen sind mit dem Antrag ungültig (Kontoloeschung::beantragen).
        $this->security->logout(false);

        return $this->redirectToRoute('konto_loeschen_beantragt', status: Response::HTTP_SEE_OTHER);
    }

    /** Nach dem Antrag: Hinweis auf die Mail. Nennt kein Konto und ist für jeden gleich. */
    #[Route('/konto-loeschen/beantragt', name: 'konto_loeschen_beantragt', methods: ['GET'])]
    public function beantragt(): Response
    {
        return $this->render('konto_loeschen/beantragt.html.twig', ['tage' => Jobsuchender::LOESCHFRIST_TAGE]);
    }

    /**
     * Der Link aus der Mail zeigt nur die Seite mit dem Knopf „Löschung abbrechen“. Der Abruf bricht nichts ab:
     * Postfächer lassen Links in Mails von Scannern vorab öffnen, und die Löschung wäre sonst ohne Zutun des
     * Inhabers aufgehoben.
     */
    #[Route('/konto-loeschung-abbrechen/{token}', name: 'konto_loeschung_abbrechen', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function abbrechenSeite(string $token): Response
    {
        if (!$this->loeschung->istAbbrechbar($token)) {
            return $this->linkUngueltig();
        }

        return $this->render('konto_loeschen/abbrechen.html.twig', ['token' => $token]);
    }

    /**
     * Der Knopf auf der Seite des Links. Danach ist das Konto nicht mehr in der Löschfrist; angemeldet wird hier
     * niemand.
     */
    #[Route('/konto-loeschung-abbrechen/{token}', name: 'konto_loeschung_abbrechen_einloesen', requirements: ['token' => self::TOKEN], methods: ['POST'])]
    public function abbrechen(string $token, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('konto-loeschung-abbrechen', $request->request->getString('_token'))) {
            // Kein AccessDeniedException: Die Firewall leitete Unangemeldete damit zur Anmeldung weiter.
            throw new AccessDeniedHttpException('Ungültiges CSRF-Token.');
        }

        if (!$this->loeschung->abbrechen($token)) {
            return $this->linkUngueltig();
        }

        $this->addFlash('erfolg', 'Die Löschung ist abgebrochen, dein Konto bleibt. Du kannst dich wieder anmelden.');

        return $this->redirectToRoute('anmelden', status: Response::HTTP_SEE_OTHER);
    }

    private function rueckfrageZeigen(Jobsuchender $jobsuchender, ?string $fehler, int $status = Response::HTTP_OK): Response
    {
        return $this->render('konto_loeschen/rueckfrage.html.twig', [
            'letzter_admin' => $this->loeschung->istLetzterAdmin($jobsuchender),
            'mailversand_fehlt' => !$this->loeschung->istMailversandEingerichtet(),
            'fehler' => $fehler,
            'tage' => Jobsuchender::LOESCHFRIST_TAGE,
        ], new Response(status: $status));
    }

    private function linkUngueltig(): Response
    {
        return $this->render('konto_loeschen/link_ungueltig.html.twig', response: new Response(status: Response::HTTP_GONE));
    }
}
