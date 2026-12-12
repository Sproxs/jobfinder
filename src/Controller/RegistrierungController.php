<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\RegistrierungType;
use App\Service\Konto\Bestaetigung;
use App\Service\Registrierung;
use App\Service\RegistrierungGeschlossen;
use App\Service\SetupTokenFalsch;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

final class RegistrierungController extends AbstractController
{
    public function __construct(
        private readonly Registrierung $registrierung,
        private readonly Security $security,
        private readonly RateLimiterFactoryInterface $setupTokenLimiter,
        private readonly RateLimiterFactoryInterface $registrierungLimiter,
    ) {
    }

    #[Route('/registrieren', name: 'registrieren', methods: ['GET', 'POST'])]
    public function registrieren(Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('startseite');
        }

        if (!$this->registrierung->istOffen()) {
            return $this->render('registrierung/geschlossen.html.twig');
        }

        $mitSetupToken = $this->registrierung->verlangtSetupToken();
        $formular = $this->createForm(RegistrierungType::class, options: ['setup_token' => $mitSetupToken]);
        $formular->handleRequest($request);

        if ($formular->isSubmitted() && $formular->isValid()) {
            /** @var array{email: string, passwort: string, setupToken?: string} $daten */
            $daten = $formular->getData();
            $setupToken = $daten['setupToken'] ?? null;

            // Jeder Versuch mit Setup-Token zählt; ein Erfolg setzt den Zähler zurück.
            // So gibt es höchstens 5 Fehlversuche pro Minute je IP.
            $limiter = $this->setupTokenLimiter->create($request->getClientIp() ?? 'unbekannt');
            if ($mitSetupToken && !$limiter->consume()->isAccepted()) {
                return $this->fehler($formular, 'setupToken', 'Zu viele Fehlversuche mit dem Setup-Token. Bitte in einer Minute erneut versuchen.', Response::HTTP_TOO_MANY_REQUESTS);
            }

            // Registrierungen sind je IP gedrosselt (ADR 0007, E2): Jede löst eine Mail aus, auch an fremde
            // Adressen. Die erste Registrierung mit Setup-Token hat ihre eigene Drossel oben.
            if (!$mitSetupToken && !$this->registrierungLimiter->create($request->getClientIp() ?? 'unbekannt')->consume()->isAccepted()) {
                return $this->fehler($formular, 'email', 'Zu viele Registrierungen von deinem Anschluss. Bitte später erneut versuchen.', Response::HTTP_TOO_MANY_REQUESTS);
            }

            try {
                $ergebnis = $this->registrierung->registrieren($daten['email'], $daten['passwort'], $setupToken);
            } catch (RegistrierungGeschlossen) {
                return $this->render('registrierung/geschlossen.html.twig');
            } catch (SetupTokenFalsch $fehler) {
                // Ohne Feld (der letzte Jobsuchende wurde inzwischen gelöscht) steht der Fehler
                // am Formular; die neu geladene Seite zeigt dann das Feld.
                return $this->fehler($formular, 'setupToken', $fehler->getMessage());
            }

            if ($mitSetupToken) {
                $limiter->reset();
            }

            // Das erste Konto der Instanz gilt ohne Bestätigungsmail als bestätigt (ADR 0007) und ist wie
            // bisher gleich angemeldet.
            if ($ergebnis->erstesKonto) {
                $this->security->login($ergebnis->jobsuchender, 'form_login', 'main');

                return $this->redirectToRoute('startseite');
            }

            // Dieselbe Antwort für neue, unbestätigte und schon bestätigte Adressen.
            return $this->redirectToRoute('registrieren_gesendet');
        }

        return $this->render('registrierung/formular.html.twig', ['formular' => $formular]);
    }

    /** Nach der Registrierung: Hinweis auf die Bestätigungsmail, für jede Adresse derselbe. */
    #[Route('/registrieren/gesendet', name: 'registrieren_gesendet', methods: ['GET'])]
    public function gesendet(): Response
    {
        return $this->render('registrierung/gesendet.html.twig', ['gueltig_stunden' => Bestaetigung::GUELTIG_STUNDEN]);
    }

    /**
     * @param FormInterface<array{email: string, passwort: string, setupToken?: string}|null> $formular
     */
    private function fehler(FormInterface $formular, string $feld, string $meldung, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): Response
    {
        $ziel = $formular->has($feld) ? $formular->get($feld) : $formular;
        $ziel->addError(new FormError($meldung));

        return $this->render('registrierung/formular.html.twig', ['formular' => $formular], new Response(status: $status));
    }
}
