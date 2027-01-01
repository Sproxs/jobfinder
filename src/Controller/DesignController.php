<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Design\Darstellung;
use App\Service\Design\NeuesDesign;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Schalter „Neues Design ansehen“ in den Einstellungen und Darstellung im Kontomenü des neuen Designs (#346). Beide
 * gelten je Gerät (Cookie), siehe {@see NeuesDesign} und {@see Darstellung}.
 */
final class DesignController extends AbstractController
{
    public function __construct(
        private readonly NeuesDesign $neuesDesign,
        private readonly RouterInterface $router,
    ) {
    }

    #[Route('/einstellungen/neues-design', name: 'einstellungen_neues_design', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function neuesDesignSchalten(Request $request): Response
    {
        $this->csrfPruefen('neues-design', $request);

        $response = $this->redirectToRoute('einstellungen', ['_fragment' => 'neues-design'], Response::HTTP_SEE_OTHER);
        if ('1' === $request->request->get('an')) {
            $this->neuesDesign->einschalten($request, $response);
            $this->addFlash('erfolg', 'Das neue Design ist auf diesem Gerät an.');
        } else {
            $this->neuesDesign->ausschalten($request, $response);
            $this->addFlash('erfolg', 'Das neue Design ist auf diesem Gerät aus.');
        }

        return $response;
    }

    #[Route('/darstellung', name: 'darstellung', methods: ['POST'])]
    public function darstellungWaehlen(Request $request): Response
    {
        $this->csrfPruefen('darstellung', $request);

        $darstellung = Darstellung::tryFrom($request->request->getString('darstellung'));
        if (null === $darstellung) {
            throw $this->createNotFoundException('Unbekannte Darstellung.');
        }

        $response = new RedirectResponse($this->ziel($request), Response::HTTP_SEE_OTHER);
        $darstellung->speichern($request, $response);

        return $response;
    }

    /**
     * Zurück zur Seite, von der das Kontomenü kam; nur Pfade dieser Seite, die es per GET gibt, sonst die Startseite.
     * Steuerzeichen sind ausgeschlossen, weil Browser Tabulator und Zeilenumbruch aus Adressen streichen
     * („/\t/fremd.example“ würde zu „//fremd.example“).
     */
    private function ziel(Request $request): string
    {
        $ziel = $request->request->getString('ziel');
        $startseite = $this->generateUrl('startseite');
        if (1 !== preg_match('#^/(?![/\\\\])[^\x00-\x20\x7f]*$#D', $ziel)) {
            return $startseite;
        }

        // Nach einer reinen POST-Route (z. B. einem Formular mit Fehlern) ergäbe die Weiterleitung per GET einen 405.
        $kontext = $this->router->getContext();
        $methode = $kontext->getMethod();
        $kontext->setMethod('GET');
        try {
            $this->router->match((string) parse_url($ziel, \PHP_URL_PATH));
        } catch (RoutingException) {
            return $startseite;
        } finally {
            $kontext->setMethod($methode);
        }

        return $ziel;
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
