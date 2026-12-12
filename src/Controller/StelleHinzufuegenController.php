<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Form\StelleHinzufuegenType;
use App\Service\Llm\Llm;
use App\Service\StelleHinzufuegen\StelleHinzufuegen;
use App\Service\StelleHinzufuegen\StellenAngaben;
use App\Service\StelleHinzufuegen\Vorausfuellen;
use App\Service\StelleHinzufuegen\Vorausfuellung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Seite „Stelle hinzufügen“ (Konzept § 4.3 „Manuell“, § 4.7 Punkt 4): Text einfügen → „Vorausfüllen“ → Formular mit
 * Firma, Titel, Orten, Beschreibung und Link, alles änderbar → bestätigen. Ohne gültigen API-Key ist „Vorausfüllen“
 * aus; das Formular lässt sich immer von Hand ausfüllen. Die Routen kennen keine IDs: Jeder arbeitet nur mit seinen
 * eigenen Angaben, seinem eigenen Key und Tageslimit.
 */
final class StelleHinzufuegenController extends AbstractController
{
    public function __construct(
        private readonly Vorausfuellen $vorausfuellen,
        private readonly StelleHinzufuegen $stelleHinzufuegen,
        private readonly Llm $llm,
    ) {
    }

    #[Route('/stelle-hinzufuegen', name: 'stelle_hinzufuegen', methods: ['GET', 'POST'])]
    public function formular(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $formular = $this->createForm(StelleHinzufuegenType::class, options: [
            'action' => $this->generateUrl('stelle_hinzufuegen'),
        ]);
        $formular->handleRequest($request);

        if ($formular->isSubmitted() && $formular->isValid()) {
            /** @var array{firma: ?string, titel: ?string, orte: ?string, beschreibung: ?string, url: ?string} $daten */
            $daten = $formular->getData();
            $sichtung = $this->stelleHinzufuegen->hinzufuegen($jobsuchender, new StellenAngaben(
                $daten['firma'] ?? '',
                $daten['titel'] ?? '',
                StelleHinzufuegenType::orte($daten['orte']),
                $daten['beschreibung'] ?? '',
                $daten['url'],
            ));

            $stelle = $sichtung->getStellenansicht();
            $this->addFlash('erfolg', \sprintf(
                '„%s“ bei %s ist jetzt ein Treffer.%s',
                $stelle->getTitel(),
                $stelle->getFirma(),
                $this->llm->istEingerichtet($jobsuchender) ? ' Die Bewertung läuft im Hintergrund.' : '',
            ));

            return $this->redirectToRoute('treffer_detail', ['id' => $sichtung->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->seite($jobsuchender, $formular, '', null, $formular->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    #[Route('/stelle-hinzufuegen/vorausfuellen', name: 'stelle_hinzufuegen_vorausfuellen', methods: ['POST'])]
    public function vorausfuellen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if (!$this->isCsrfTokenValid('stelle-vorausfuellen', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $text = trim($request->request->getString('text'));
        $fehler = match (true) {
            '' === $text => 'Bitte füge den Text einer Anzeige ein.',
            mb_strlen($text) > Vorausfuellen::MAX_TEXT => \sprintf('Der Text ist zu lang (höchstens %s Zeichen).', number_format(Vorausfuellen::MAX_TEXT, 0, ',', '.')),
            default => null,
        };
        if (null !== $fehler) {
            return $this->seite($jobsuchender, $this->formularMit(StellenAngaben::leerMitText('')), $text, null, Response::HTTP_UNPROCESSABLE_ENTITY, $fehler);
        }

        $vorausfuellung = $this->vorausfuellen->vorausfuellen($jobsuchender, $text);

        return $this->seite($jobsuchender, $this->formularMit($vorausfuellung->angaben), $text, $vorausfuellung);
    }

    /**
     * @param FormInterface<covariant array{firma: ?string, titel: ?string, orte: ?string, beschreibung: ?string, url: ?string}|null> $formular
     */
    private function seite(
        Jobsuchender $jobsuchender,
        FormInterface $formular,
        string $text,
        ?Vorausfuellung $vorausfuellung,
        int $status = Response::HTTP_OK,
        ?string $textFehler = null,
    ): Response {
        return $this->render('stelle_hinzufuegen/formular.html.twig', [
            'formular' => $formular,
            'text' => $text,
            'text_fehler' => $textFehler,
            'max_text' => Vorausfuellen::MAX_TEXT,
            'vorausfuellung' => $vorausfuellung,
            'api_key_zustand' => $this->llm->zustand($jobsuchender),
            'llm_rest_heute' => $this->llm->restHeute($jobsuchender),
        ], new Response(status: $status));
    }

    /**
     * @return FormInterface<array{firma: ?string, titel: ?string, orte: ?string, beschreibung: ?string, url: ?string}>
     */
    private function formularMit(StellenAngaben $angaben): FormInterface
    {
        return $this->createForm(StelleHinzufuegenType::class, [
            'firma' => $angaben->firma,
            'titel' => $angaben->titel,
            'orte' => implode("\n", $angaben->orte),
            'beschreibung' => $angaben->beschreibung,
            'url' => $angaben->url,
        ], [
            'action' => $this->generateUrl('stelle_hinzufuegen'),
        ]);
    }
}
