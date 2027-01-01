<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Versandmodus;
use App\Repository\SichtungRepository;
use App\Repository\SuchprofilRepository;
use App\Service\AutomatischeBewerbung\Bewerben;
use App\Service\AutomatischeBewerbung\Bewerbungsauswahl;
use App\Service\Trefferliste\Trefferfilter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * „Bewerben“ und „Stoppen“ (Konzept § 4.12, #344) aus der Trefferliste und der Detailansicht.
 *
 * - **Bewerben** bei „Neu“ und „Gemerkt“, solange die Stelle ausgeschrieben ist (sonst abgelehnt, denn es ginge nie
 *   etwas raus): Ist der Versand aus oder das Konto nicht freigegeben (oder ruht es), geht
 *   nichts von selbst raus; der Knopf führt dann zum Abschnitt „Anschreiben“ der Detailansicht und sagt das (Regel 9).
 *   Ging an dieselbe Firma in den letzten 90 Tagen schon eine Bewerbung, kommt vorher eine eigene Rückfrage-Seite mit
 *   Stelle und Datum (Regel 7, auch ohne JavaScript); erst deren Knopf bewirbt. Die Meldung danach nennt den Probelauf
 *   (Regel 8) und eine erreichte Tagesgrenze (Regel 6).
 * - **Stoppen** an einer noch nicht verschickten automatischen Bewerbung; nur für freigegebene Konten, sonst 404.
 *
 * Nur an eigenen Treffern, sonst 404. Mit `ziel=liste` geht es zur Trefferliste zurück (mit ihren Filtern), sonst zur
 * Detailansicht.
 */
final class BewerbenController extends AbstractController
{
    public const string MELDUNG_NICHTS_VON_SELBST = 'Der Versand deiner Bewerbungen ist aus, deshalb geht nichts von selbst raus. Schreib hier das Anschreiben und bewirb dich selbst, oder schalte den Versand in den Einstellungen ein.';
    public const string MELDUNG_NICHT_FREIGEGEBEN = 'Automatisch bewerben ist für dein Konto nicht freigegeben, deshalb geht nichts von selbst raus. Schreib hier das Anschreiben und bewirb dich selbst.';
    public const string MELDUNG_NICHT_AUSGESCHRIEBEN = 'Die Stelle ist nicht mehr ausgeschrieben, deshalb gibt es hier kein „Bewerben“: Von selbst geht keine Bewerbung raus.';
    public const string MELDUNG_KONTO_RUHT = 'Dein Konto ruht, deshalb geht nichts von selbst raus. Schreib hier das Anschreiben und bewirb dich selbst.';

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly SuchprofilRepository $suchprofile,
        private readonly Bewerben $bewerben,
        private readonly Bewerbungsauswahl $auswahl,
    ) {
    }

    #[Route('/treffer/{id}/bewerben', name: 'treffer_bewerben', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function bewerben(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('treffer-bewerben-'.$id, $request);

        if (!Bewerben::moeglich($sichtung)) {
            $this->addFlash('fehler', \in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true) && !$sichtung->getStellenansicht()->istAusgeschrieben()
                ? self::MELDUNG_NICHT_AUSGESCHRIEBEN
                : '„Bewerben“ gibt es nur bei Treffern auf „Neu“ oder „Gemerkt“.');

            return $this->zurueck($sichtung, $request, $jobsuchender);
        }
        if (!Bewerbungsauswahl::kontoBewirbt($jobsuchender)) {
            $this->addFlash('fehler', match (true) {
                !$jobsuchender->istAutomatischBewerbenFreigegeben() => self::MELDUNG_NICHT_FREIGEGEBEN,
                $jobsuchender->ruht() => self::MELDUNG_KONTO_RUHT,
                default => self::MELDUNG_NICHTS_VON_SELBST,
            });

            return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#anschreiben', Response::HTTP_SEE_OTHER);
        }
        $bestaetigt = '1' === $request->request->getString('firma_bestaetigt');
        if (!$bestaetigt && null !== $this->bewerben->rueckfrage($sichtung)) {
            $parameter = ['id' => $sichtung->getId()] + $this->zielParameter($request, $jobsuchender);

            return $this->redirectToRoute('treffer_bewerben_firma', $parameter, Response::HTTP_SEE_OTHER);
        }

        $this->bewerben->bewerben($sichtung, $bestaetigt);
        $this->addFlash('erfolg', $this->meldung($sichtung, $jobsuchender));

        return $this->zurueck($sichtung, $request, $jobsuchender);
    }

    /**
     * Rückfrage vor „Bewerben“, wenn an dieselbe Firma in den letzten 90 Tagen schon eine Bewerbung ging (Regel 7):
     * nennt Stelle und Datum. „Abbrechen“ ändert nichts. Ist keine Rückfrage (mehr) nötig oder geht es gar nicht, geht es
     * zurück.
     */
    #[Route('/treffer/{id}/bewerben/firma', name: 'treffer_bewerben_firma', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function firmaNachfragen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $fruehere = Bewerben::moeglich($sichtung) && Bewerbungsauswahl::kontoBewirbt($jobsuchender) ? $this->bewerben->rueckfrage($sichtung) : null;
        if (null === $fruehere) {
            return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#automatische-bewerbung', Response::HTTP_SEE_OTHER);
        }
        $ziel = $request->query->all();
        unset($ziel['id']);

        return $this->render('bewerben/firma.html.twig', [
            'sichtung' => $sichtung,
            'fruehere' => $fruehere,
            'ziel' => array_filter($ziel, static fn (mixed $wert): bool => \is_string($wert)),
            'zurueck' => 'liste' === $request->query->getString('ziel')
                ? $this->generateUrl('startseite', $this->listenParameter($request->query->all(), $jobsuchender))
                : $this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]),
            'versand' => $jobsuchender->getVersand(),
        ]);
    }

    #[Route('/treffer/{id}/bewerbung/stoppen', name: 'treffer_bewerbung_stoppen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function stoppen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('treffer-bewerbung-stoppen-'.$id, $request);

        if (!$this->bewerben->stoppbar($sichtung)) {
            $this->addFlash('fehler', 'Hier läuft keine automatische Bewerbung, die sich noch stoppen lässt.');
        } else {
            $this->bewerben->stoppen($sichtung);
            $this->addFlash('erfolg', 'Gestoppt: Diese Bewerbung geht nicht raus, und der Jobfinder bewirbt sich hier nicht mehr von selbst. Mit „Bewerben“ geht es weiter.');
        }
        if ('bewerbungen' === $request->request->getString('ziel')) {
            return $this->redirect($this->generateUrl('bewerbungen').'#automatisch-bewerben', Response::HTTP_SEE_OTHER);
        }

        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#automatische-bewerbung', Response::HTTP_SEE_OTHER);
    }

    private function meldung(Sichtung $sichtung, Jobsuchender $jobsuchender): string
    {
        $teile = [\sprintf('Du bewirbst dich auf „%s“ bei %s: Die KI schreibt das Anschreiben, eine zweite KI prüft es, danach geht die Bewerbung von selbst raus, ohne Abstand und vor den übrigen. Fehlt etwas, steht sie unter „Wartet auf dich“.', $sichtung->getStellenansicht()->getTitel(), $sichtung->getStellenansicht()->getFirma())];
        if (Versandmodus::Probelauf === $jobsuchender->getVersand()) {
            $teile[] = 'Probelauf: Die Mail geht nur an deine eigene Adresse, an keine Firma.';
        }
        if ($this->bewerben->tagesgrenzeErreicht($sichtung)) {
            $teile[] = 'Deine Tagesgrenze ist heute erreicht; die Bewerbung geht morgen als Erste raus.';
        }
        $sperrgrund = $this->auswahl->kontoSperrgrund($jobsuchender);
        if (null !== $sperrgrund) {
            $teile[] = 'Gerade lässt sich nichts vorbereiten: '.$sperrgrund.' Der Jobfinder holt es nach, sobald es geht.';
        }

        return implode(' ', $teile);
    }

    /**
     * @return array<string, string>
     */
    private function zielParameter(Request $request, Jobsuchender $jobsuchender): array
    {
        if ('liste' !== $request->request->getString('ziel')) {
            return [];
        }
        $parameter = ['ziel' => 'liste'] + $this->listenParameter($request->request->all(), $jobsuchender);
        $seite = $request->request->getInt('seite', 1);
        if ($seite > 1) {
            $parameter['seite'] = (string) $seite;
        }

        return $parameter;
    }

    /**
     * Die Filter der Trefferliste aus Formular- oder Query-Parametern, nur nach eigenen Suchprofilen.
     *
     * @param array<string, mixed> $parameter
     *
     * @return array<string, string>
     */
    private function listenParameter(array $parameter, Jobsuchender $jobsuchender): array
    {
        $eigene = array_map(static fn ($suchprofil): int => (int) $suchprofil->getId(), $this->suchprofile->vonJobsuchendem($jobsuchender));
        $ergebnis = Trefferfilter::ausParametern($parameter, $eigene)->parameter();
        $seite = isset($parameter['seite']) && \is_string($parameter['seite']) ? (int) $parameter['seite'] : 1;
        if ($seite > 1) {
            $ergebnis['seite'] = (string) $seite;
        }

        return $ergebnis;
    }

    private function zurueck(Sichtung $sichtung, Request $request, Jobsuchender $jobsuchender): RedirectResponse
    {
        if ('liste' === $request->request->getString('ziel')) {
            return $this->redirectToRoute('startseite', $this->listenParameter($request->request->all(), $jobsuchender), Response::HTTP_SEE_OTHER);
        }

        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#automatische-bewerbung', Response::HTTP_SEE_OTHER);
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
