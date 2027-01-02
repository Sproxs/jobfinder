<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Entity\Sichtung;
use App\Form\GanzeAnzeigeType;
use App\Repository\SichtungRepository;
use App\Service\AlertMail\GanzeAnzeigeEinfuegen;
use App\Service\Llm\Llm;
use App\Service\StelleHinzufuegen\HttpUrl;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Service\StelleHinzufuegen\UrlVorausfuellen;
use App\Service\StelleHinzufuegen\Vorausfuellen;
use App\Service\StelleHinzufuegen\Vorausfuellung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * „Ganze Anzeige einfügen“ an einem Treffer (Konzept § 4.3 „Job-Alert-Mails“, § 4.7, #376): Kennt der Jobfinder nur
 * kurze Angaben aus einer Mail, holt der Jobsuchende die ganze Anzeige per Link („Abrufen“) oder fügt ihren Text ein
 * („Vorausfüllen“), genau wie bei „Stelle hinzufügen“ (UrlVorausfuellen, Vorausfuellen: gleiche Schutzregeln und
 * Grenzen), sieht Titel und Text, ändert sie bei Bedarf und bestätigt. Gespeichert wird an der Anzeige aus der Mail
 * (GanzeAnzeigeEinfuegen).
 *
 * Nur der Empfänger der Mail kommt an die Seiten: Fremde Treffer, Sichtungen ohne Treffer und Treffer, an denen es
 * nichts zu vervollständigen gibt (etwa mit voller Beschreibung), gibt es hier nicht (404). Jeder POST braucht ein
 * CSRF-Token zu genau diesem Treffer.
 */
final class GanzeAnzeigeController extends AbstractController
{
    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly GanzeAnzeigeEinfuegen $ganzeAnzeige,
        private readonly Vorausfuellen $vorausfuellen,
        private readonly UrlVorausfuellen $urlVorausfuellen,
        private readonly Llm $llm,
    ) {
    }

    #[Route('/treffer/{id}/ganze-anzeige', name: 'ganze_anzeige', requirements: ['id' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    public function formular(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        [$sichtung, $anzeige] = $this->angebot($id, $jobsuchender);
        $formular = $this->formularMit($sichtung, $this->titel($sichtung, $anzeige), '', null);
        $formular->handleRequest($request);

        if ($formular->isSubmitted() && $formular->isValid()) {
            /** @var array{titel: ?string, beschreibung: ?string, link: ?string} $daten */
            $daten = $formular->getData();
            $ergebnis = $this->ganzeAnzeige->einfuegen($sichtung, trim($daten['titel'] ?? ''), trim($daten['beschreibung'] ?? ''), $daten['link']);

            if (!$ergebnis->istTreffer) {
                $this->addFlash('erfolg', 'Die ganze Anzeige ist übernommen.');
                $this->addFlash('fehler', \sprintf(
                    '„%s“ bei %s ist danach kein Treffer mehr. Gescheitert an: %s. Du findest die Stelle unter „Sichtungen“ und kannst sie dort trotzdem aufnehmen.',
                    $sichtung->getStellenansicht()->getTitel(),
                    $sichtung->getStellenansicht()->getFirma(),
                    implode('; ', $ergebnis->gruende()),
                ));

                return $this->redirectToRoute('sichtungen', status: Response::HTTP_SEE_OTHER);
            }

            $this->addFlash('erfolg', 'Die ganze Anzeige ist übernommen.'.($ergebnis->neuBewertet
                ? ' Der Treffer wird neu bewertet; die Bewertung erscheint hier, sobald sie fertig ist, die bisherigen bleiben erhalten.'
                : ''));

            return $this->redirectToRoute('treffer_detail', ['id' => $sichtung->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->seite($sichtung, $anzeige, $formular, '', null, $formular->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    #[Route('/treffer/{id}/ganze-anzeige/text', name: 'ganze_anzeige_text', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function perText(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        [$sichtung, $anzeige] = $this->angebot($id, $jobsuchender);
        $this->csrfPruefen('ganze-anzeige-text-'.$id, $request);

        $text = trim($request->request->getString('text'));
        // Link aus einem gescheiterten Abruf: Er bleibt Link der ganzen Anzeige, wenn der Text danach eingefügt wird.
        $link = trim($request->request->getString('link'));
        $link = HttpUrl::istGueltig($link) ? $link : '';
        $fehler = match (true) {
            '' === $text => 'Bitte füge den Text der Anzeige ein.',
            mb_strlen($text) > Vorausfuellen::MAX_TEXT => \sprintf('Der Text ist zu lang (höchstens %s Zeichen).', number_format(Vorausfuellen::MAX_TEXT, 0, ',', '.')),
            default => null,
        };
        if (null !== $fehler) {
            return $this->seite($sichtung, $anzeige, $this->formularMit($sichtung, $this->titel($sichtung, $anzeige), '', '' === $link ? null : $link), $text, null, Response::HTTP_UNPROCESSABLE_ENTITY, $fehler, link: $link);
        }

        $vorausfuellung = $this->vorausfuellen->vorausfuellen($jobsuchender, $text);

        return $this->seite($sichtung, $anzeige, $this->vorausgefuellt($sichtung, $anzeige, $vorausfuellung, '' === $link ? null : $link), $text, $vorausfuellung, link: $link);
    }

    #[Route('/treffer/{id}/ganze-anzeige/link', name: 'ganze_anzeige_link', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function perLink(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        [$sichtung, $anzeige] = $this->angebot($id, $jobsuchender);
        $this->csrfPruefen('ganze-anzeige-link-'.$id, $request);

        $link = trim($request->request->getString('link'));
        if (!HttpUrl::istGueltig($link)) {
            return $this->seite($sichtung, $anzeige, $this->formularMit($sichtung, $this->titel($sichtung, $anzeige), '', null), '', null, Response::HTTP_UNPROCESSABLE_ENTITY,
                link: $link, linkFehler: SeitenabrufFehlgeschlagen::ungueltigeUrl()->getMessage());
        }

        try {
            $vorausfuellung = $this->urlVorausfuellen->vorausfuellen($jobsuchender, $link);
        } catch (SeitenabrufFehlgeschlagen $e) {
            // Einfügen als Text anbieten (etwa bei StepStone); der Link bleibt und geht mit dem Text mit.
            return $this->seite($sichtung, $anzeige, $this->formularMit($sichtung, $this->titel($sichtung, $anzeige), '', $link), '', null, Response::HTTP_UNPROCESSABLE_ENTITY,
                link: $link, linkFehler: $e->getMessage());
        }

        return $this->seite($sichtung, $anzeige, $this->vorausgefuellt($sichtung, $anzeige, $vorausfuellung, $link), '', $vorausfuellung, link: $link, perLink: true);
    }

    /**
     * Der eigene Treffer und die Anzeige aus der Mail, die er vervollständigen kann; sonst 404.
     *
     * @return array{Sichtung, Anzeige}
     */
    private function angebot(int $id, Jobsuchender $jobsuchender): array
    {
        $sichtung = $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
        $anzeige = $this->ganzeAnzeige->anzeigeAm($sichtung)
            ?? throw $this->createNotFoundException('An diesem Treffer gibt es nichts zu vervollständigen.');

        return [$sichtung, $anzeige];
    }

    /**
     * Der bisherige Titel, wie der Jobsuchende ihn sieht: der der Anzeige aus der Mail, sonst der der Stelle.
     */
    private function titel(Sichtung $sichtung, Anzeige $anzeige): string
    {
        return $anzeige->getTitel() ?? $sichtung->getStellenansicht()->getTitel();
    }

    /**
     * Titel und Text aus der Vorausfüllung; hat das LLM keinen Titel gelesen (oder nicht vorausgefüllt), bleibt der
     * bisherige zum Ändern stehen.
     *
     * @return FormInterface<array{titel: ?string, beschreibung: ?string, link: ?string}>
     */
    private function vorausgefuellt(Sichtung $sichtung, Anzeige $anzeige, Vorausfuellung $vorausfuellung, ?string $link): FormInterface
    {
        $titel = trim($vorausfuellung->angaben->titel);

        return $this->formularMit($sichtung, '' === $titel ? $this->titel($sichtung, $anzeige) : $titel, $vorausfuellung->angaben->beschreibung, $link);
    }

    /**
     * @return FormInterface<array{titel: ?string, beschreibung: ?string, link: ?string}>
     */
    private function formularMit(Sichtung $sichtung, string $titel, string $beschreibung, ?string $link): FormInterface
    {
        return $this->createForm(GanzeAnzeigeType::class, ['titel' => $titel, 'beschreibung' => $beschreibung, 'link' => $link], [
            'action' => $this->generateUrl('ganze_anzeige', ['id' => $sichtung->getId()]),
            'csrf_token_id' => 'ganze-anzeige-'.$sichtung->getId(),
        ]);
    }

    /**
     * @param FormInterface<covariant array{titel: ?string, beschreibung: ?string, link: ?string}|null> $formular
     */
    private function seite(
        Sichtung $sichtung,
        Anzeige $anzeige,
        FormInterface $formular,
        string $text,
        ?Vorausfuellung $vorausfuellung,
        int $status = Response::HTTP_OK,
        ?string $textFehler = null,
        string $link = '',
        ?string $linkFehler = null,
        bool $perLink = false,
    ): Response {
        $jobsuchender = $sichtung->getJobsuchender();

        return $this->render('ganze_anzeige/formular.html.twig', [
            'sichtung' => $sichtung,
            'stelle' => $sichtung->getStellenansicht(),
            'anzeige' => $anzeige,
            'formular' => $formular,
            'text' => $text,
            'text_fehler' => $textFehler,
            'link' => $link,
            'link_fehler' => $linkFehler,
            'per_link' => $perLink,
            'max_text' => Vorausfuellen::MAX_TEXT,
            'vorausfuellung' => $vorausfuellung,
            'api_key_zustand' => $this->llm->zustand($jobsuchender, KiFunktion::Vorausfuellen),
            'llm_rest_heute' => $this->llm->restHeute($jobsuchender, KiFunktion::Vorausfuellen),
        ], new Response(status: $status));
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
