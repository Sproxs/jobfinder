<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Suchprofil;
use App\Form\AnschreibenHochladenType;
use App\Form\AnsprechpartnerType;
use App\Form\TerminType;
use App\Repository\BewertungRepository;
use App\Repository\SichtungRepository;
use App\Repository\SuchprofilRepository;
use App\Repository\TerminRepository;
use App\Service\AlertMail\GanzeAnzeigeEinfuegen;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Bewerbung\Bewerbungsuebersicht;
use App\Service\Bewerbung\BeworbenAmEingabe;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewertung\NeuBewerten;
use App\Service\Dokument\Dokumentenablage;
use App\Service\KiFreigabe\KiFreigabeAnfragen;
use App\Service\Llm\Llm;
use App\Service\Mappe\Bewerbungsmappe;
use App\Service\Sichtung\Bewerbungsstandwechsel;
use App\Service\Sichtung\Entfernungsmessung;
use App\Service\Termin\TerminAngaben;
use App\Service\Zuordnung\VorschlaegeZumTrennen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Detailansicht eines Treffers (Konzept § 4.7 Punkt 2): Angaben der Stelle mit allen Orten und Anzeigen, die
 * aktuelle Bewertung samt früheren und dem Button „Neu bewerten“ (NeuBewertenController), frei wählbarer
 * Bewerbungsstand mit Verlauf und „Beworben am“ (#330), Termine (TerminController), Hinweis auf Funkstille (BewerbungenController), Bewerbungsadresse (BewerbungsadresseController), Ansprechpartner (AnsprechpartnerController), Anschreiben (AnschreibenController), Bewerbungsmappe samt Anschreiben als PDF (MappeController), „Ganze Anzeige einfügen“ (GanzeAnzeigeController) und Notizen. Fremde Treffer und Sichtungen ohne Treffer gibt es
 * für den Jobsuchenden nicht (404).
 */
final class DetailansichtController extends AbstractController
{
    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly SuchprofilRepository $suchprofile,
        private readonly Entfernungsmessung $entfernungsmessung,
        private readonly Bewerbungsstandwechsel $wechsel,
        private readonly EntityManagerInterface $entityManager,
        private readonly BewertungRepository $bewertungen,
        private readonly NeuBewerten $neuBewerten,
        private readonly Llm $llm,
        private readonly KiFreigabeAnfragen $kiFreigabeAnfragen,
        private readonly TerminRepository $termine,
        private readonly Ansprechpartnerverwaltung $ansprechpartner,
        private readonly Bewerbungsuebersicht $bewerbungsuebersicht,
        private readonly Dokumentenablage $ablage,
        private readonly Bewerbungsmappe $mappe,
        private readonly Anschreibenverwaltung $anschreiben,
        private readonly VorschlaegeZumTrennen $vorschlaegeZumTrennen,
        private readonly Bewerbungsadressen $bewerbungsadressen,
        private readonly Bewerbungsvorbereitung $bewerbungsvorbereitung,
        private readonly ClockInterface $clock,
        private readonly GanzeAnzeigeEinfuegen $ganzeAnzeige,
    ) {
    }

    #[Route('/treffer/{id}', name: 'treffer_detail', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function anzeigen(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $stelle = $sichtung->getStelle();
        $bewertungen = $this->bewertungen->vonSichtung($sichtung);
        $bewertungAus = $this->llm->zustand($jobsuchender)->bewertungAus();
        $belegt = $this->ablage->belegt($jobsuchender);

        return $this->render('detailansicht/anzeigen.html.twig', [
            'sichtung' => $sichtung,
            // Die Stelle, wie der Jobsuchende sie sieht: ohne manuelle Anzeigen anderer und deren Angaben (ADR 0007)
            'stelle' => $sichtung->getStellenansicht(),
            'orte' => $this->entfernungsmessung->orteMitEntfernung($jobsuchender, $stelle),
            'bestandeneSuchprofile' => $this->bestandeneSuchprofile($sichtung, $jobsuchender),
            'verlauf' => array_reverse($sichtung->getVerlauf()),
            // Nur kurze Angaben aus einer Mail: Hinweis und „Ganze Anzeige einfügen“ (GanzeAnzeigeController, #376); sonst null
            'ganze_anzeige' => $this->ganzeAnzeige->anzeigeAm($sichtung),
            // „Beworben am“ mit Feld zum Ändern (#330); null = keine Bewerbung, dann fehlt es
            'beworben_am_automatisch' => $sichtung->istBewerbung() ? $sichtung->beworbenAmAutomatisch() : null,
            'beworben_am_fruehestens' => BeworbenAmEingabe::FRUEHESTENS,
            'heute' => $this->clock->now()->setTimezone(new \DateTimeZone(BeworbenAmEingabe::ZEITZONE)),
            'staende' => Bewerbungsstand::cases(),
            'bewertung' => $bewertungen[0] ?? null,
            'fruehere_bewertungen' => \array_slice($bewertungen, 1),
            'neu_bewerten_sperrgrund' => $this->neuBewerten->sperrgrundFuer($sichtung),
            // Ohne gültigen API-Key der Hinweis statt „noch nicht bewertet“ (ADR 0006, K5)
            'bewertung_aus' => $bewertungAus,
            // Im Hinweis der Knopf „KI-Freigabe anfragen“ bzw. der Stand der Anfrage (#197); null = kommt nicht in Frage
            'ki_freigabe_anfrage' => null === $bewertungAus ? null : $this->kiFreigabeAnfragen->stand($jobsuchender),
            // Termine mit Kalenderdatei und das Formular „Termin anlegen“ (TerminController, #212)
            'termine' => $termine = $this->termine->vonSichtung($sichtung),
            // Hinweis auf Funkstille mit Knopf „Nachfassen“ (BewerbungenController, #214)
            'funkstille' => $this->bewerbungsuebersicht->funkstilleBei($sichtung, $termine),
            'funkstille_tage' => $jobsuchender->getFunkstilleTage(),
            'termin_formular' => $this->createForm(TerminType::class, TerminAngaben::neu(), [
                'action' => $this->generateUrl('termin_anlegen', ['id' => $sichtung->getId()]),
            ])->createView(),
            // Ansprechpartner entschlüsselt und das Formular „Ansprechpartner anlegen“ (AnsprechpartnerController, #213);
            // ohne Server-Schlüssel statt des Formulars ein Hinweis
            'ansprechpartner' => $this->ansprechpartner->liste($sichtung),
            'ansprechpartner_formular' => $this->ansprechpartner->istEingerichtet()
                ? $this->createForm(AnsprechpartnerType::class, new AnsprechpartnerAngaben(), [
                    'action' => $this->generateUrl('ansprechpartner_anlegen', ['id' => $sichtung->getId()]),
                ])->createView()
                : null,
            // Bewerbungsmappe (MappeController, #217): Anschreiben als PDF, Auswahl der Dokumente, festgehaltene Downloads
            'anschreiben_pdf' => $this->ablage->anschreiben($sichtung),
            'anschreiben_formular' => $this->ablage->istEingerichtet()
                ? $this->createForm(AnschreibenHochladenType::class, options: [
                    'action' => $this->generateUrl('mappe_anschreiben_hochladen', ['id' => $sichtung->getId()]),
                    'belegt' => $belegt,
                ])->createView()
                : null,
            'max_datei' => Dokumentenablage::MAX_DATEI,
            'meldung_zu_gross' => Dokumentenablage::meldungZuGross($belegt),
            'mappe_auswahl' => $this->mappe->auswahl($sichtung),
            'mappen' => $this->mappe->festgehaltene($sichtung),
            // Anschreiben mit Knopf „Anschreiben entwerfen“ (AnschreibenController, #215)
            'anschreiben' => $this->anschreiben->stand($sichtung),
            // „Ist eigene Stelle?“ und der Stand der eigenen Vorschläge zum Trennen (VorschlagZumTrennenController, #234)
            'vorschlaege_zum_trennen' => $this->vorschlaegeZumTrennen->amTreffer($sichtung),
            // Bewerbungsadresse aus dem Anzeigentext oder die eigene, mit Ändern und Entfernen (BewerbungsadresseController, #299);
            // nur für Konten, die für das automatische Bewerben freigegeben sind (Konzept § 4.12)
            'bewerbungsadresse' => $jobsuchender->istAutomatischBewerbenFreigegeben() ? $this->bewerbungsadressen->amTreffer($sichtung) : null,
            'bewerbungsadressen_eingerichtet' => $this->bewerbungsadressen->istEingerichtet(),
            // Automatische Bewerbung (#302) nur für freigegebene Konten
            'automatische_bewerbung' => $jobsuchender->istAutomatischBewerbenFreigegeben() ? $this->bewerbungsvorbereitung->ansicht($sichtung) : null,
        ]);
    }

    #[Route('/treffer/{id}/stand', name: 'treffer_stand', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function stand(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('treffer-stand-'.$id, $request);

        $nach = Bewerbungsstand::tryFrom($request->request->getString('stand'))
            ?? throw new BadRequestHttpException('Unbekannter Bewerbungsstand.');
        $verwerfgrund = trim($request->request->getString('verwerfgrund'));

        // Das Feld ist mit dem bisherigen Verwerfgrund vorbelegt; beim Wechsel weg von „Verworfen“ zählt nur ein
        // neu eingegebener Grund als Fehler, der unveränderte verfällt mit dem Wechsel.
        if (Bewerbungsstand::Verworfen !== $nach && $verwerfgrund === $sichtung->getVerwerfgrund()) {
            $verwerfgrund = '';
        }

        if ('' !== $verwerfgrund && Bewerbungsstand::Verworfen !== $nach) {
            $this->addFlash('fehler', 'Einen Verwerfgrund gibt es nur bei „Verworfen“. Der Stand ist unverändert.');

            return $this->zurueck($sichtung);
        }

        $this->wechsel->wechseln($sichtung, $nach, $verwerfgrund);
        $this->addFlash('erfolg', \sprintf('„%s“ bei %s steht jetzt auf „%s“.', $sichtung->getStellenansicht()->getTitel(), $sichtung->getStellenansicht()->getFirma(), $nach->bezeichnung()));

        return $this->zurueck($sichtung);
    }

    /**
     * Eigenes Datum „Beworben am“ (#330, Konzept § 4.11): leer stellt das automatische wieder her; ein ungültiges oder
     * eines in der Zukunft (nach Europe/Berlin) wird mit Hinweis abgelehnt. Nur bei Bewerbungen (sonst 400).
     */
    #[Route('/treffer/{id}/beworben-am', name: 'treffer_beworben_am', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function beworbenAm(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('treffer-beworben-am-'.$id, $request);
        if (!$sichtung->istBewerbung()) {
            throw new BadRequestHttpException('Der Treffer ist keine Bewerbung.');
        }

        try {
            $tag = BeworbenAmEingabe::lesen($request->request->getString('beworben_am'), $this->clock->now());
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('fehler', $e->getMessage());

            return $this->zurueck($sichtung);
        }

        $sichtung->beworbenAmAendern($tag);
        $this->entityManager->flush();
        $this->addFlash('erfolg', null === $tag ? '„Beworben am“ ist wieder automatisch.' : \sprintf('„Beworben am“ ist jetzt der %s.', $tag->format('d.m.Y')));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/notizen', name: 'treffer_notizen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function notizen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('treffer-notizen-'.$id, $request);

        $sichtung->notizenSetzen($request->request->getString('notizen'));
        $this->entityManager->flush();
        $this->addFlash('erfolg', 'Notizen gespeichert.');

        return $this->zurueck($sichtung);
    }

    /**
     * Die eigenen Suchprofile, die die Stelle beim letzten Sichten bestanden hat, nach Namen. Gelöschte
     * Suchprofile fehlen.
     *
     * @return list<Suchprofil>
     */
    private function bestandeneSuchprofile(Sichtung $sichtung, Jobsuchender $jobsuchender): array
    {
        $bestanden = $sichtung->getBestandeneSuchprofile();

        return array_values(array_filter(
            $this->suchprofile->vonJobsuchendem($jobsuchender),
            static fn (Suchprofil $suchprofil): bool => \in_array($suchprofil->getId(), $bestanden, true),
        ));
    }

    private function zurueck(Sichtung $sichtung): RedirectResponse
    {
        return $this->redirectToRoute('treffer_detail', ['id' => $sichtung->getId()], Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
