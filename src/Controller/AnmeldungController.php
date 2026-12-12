<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\KontoUnbestaetigt;
use App\Service\Registrierung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class AnmeldungController extends AbstractController
{
    /** Das Absenden verarbeitet der form_login-Authenticator der Firewall. */
    #[Route('/anmelden', name: 'anmelden', methods: ['GET', 'POST'])]
    public function anmelden(AuthenticationUtils $authenticationUtils, Registrierung $registrierung): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('startseite');
        }

        $fehler = $authenticationUtils->getLastAuthenticationError();

        return $this->render('anmeldung/anmelden.html.twig', [
            'letzte_email' => $authenticationUtils->getLastUsername(),
            'fehler' => $fehler,
            // Nur nach richtigem Passwort (UnbestaetigtesKontoListener): Hinweis mit „Mail erneut senden“
            'konto_unbestaetigt' => $fehler instanceof KontoUnbestaetigt,
            'registrierung_offen' => $registrierung->istOffen(),
        ], new Response(status: null === $fehler ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Wird von der Firewall abgefangen (logout). */
    #[Route('/abmelden', name: 'abmelden', methods: ['POST'])]
    public function abmelden(): never
    {
        throw new \LogicException('Die Firewall übernimmt das Abmelden.');
    }
}
