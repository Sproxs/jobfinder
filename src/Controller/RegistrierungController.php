<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\RegistrierungType;
use App\Service\EmailBereitsRegistriert;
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
    ) {
    }

    #[Route('/registrieren', name: 'registrieren', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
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

            try {
                $jobsuchender = $this->registrierung->registrieren($daten['email'], $daten['passwort'], $setupToken);
            } catch (RegistrierungGeschlossen) {
                return $this->render('registrierung/geschlossen.html.twig');
            } catch (SetupTokenFalsch $fehler) {
                // Ohne Feld (der letzte Jobsuchende wurde inzwischen gelöscht) steht der Fehler
                // am Formular; die neu geladene Seite zeigt dann das Feld.
                return $this->fehler($formular, 'setupToken', $fehler->getMessage());
            } catch (EmailBereitsRegistriert $fehler) {
                return $this->fehler($formular, 'email', $fehler->getMessage());
            }

            if ($mitSetupToken) {
                $limiter->reset();
            }

            $this->security->login($jobsuchender, 'form_login', 'main');

            return $this->redirectToRoute('startseite');
        }

        return $this->render('registrierung/formular.html.twig', ['formular' => $formular]);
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
