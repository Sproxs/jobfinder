<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\RegistrierungType;
use App\Service\EmailBereitsRegistriert;
use App\Service\Registrierung;
use App\Service\RegistrierungGeschlossen;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RegistrierungController extends AbstractController
{
    public function __construct(
        private readonly Registrierung $registrierung,
        private readonly Security $security,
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

        $formular = $this->createForm(RegistrierungType::class);
        $formular->handleRequest($request);

        if ($formular->isSubmitted() && $formular->isValid()) {
            /** @var array{email: string, passwort: string} $daten */
            $daten = $formular->getData();

            try {
                $jobsuchender = $this->registrierung->registrieren($daten['email'], $daten['passwort']);
            } catch (RegistrierungGeschlossen) {
                return $this->render('registrierung/geschlossen.html.twig');
            } catch (EmailBereitsRegistriert $fehler) {
                $formular->get('email')->addError(new FormError($fehler->getMessage()));

                return $this->render('registrierung/formular.html.twig', ['formular' => $formular], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $this->security->login($jobsuchender, 'form_login', 'main');

            return $this->redirectToRoute('startseite');
        }

        return $this->render('registrierung/formular.html.twig', ['formular' => $formular]);
    }
}
