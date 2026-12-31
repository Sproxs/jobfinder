<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\AutomatischeBewerbungRepository;
use App\Repository\SichtungRepository;
use App\Service\AutomatischeBewerbung\Bewerbungsfreigabe;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\AutomatischeBewerbung\Versandzeit;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Sichtung\Bewerbungsstandwechsel;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Automatische Bewerbung in der Detailansicht eines Treffers (Konzept § 4.12, #302): „Bewerbung vorbereiten“ stößt
 * Schreiben und Prüfen im Worker an; der Abschnitt lässt sich allein abrufen, damit die Seite während „wird
 * vorbereitet“ nachlädt. Verschickt wird hier nichts (AutomatischeBewerbungVersand, #303); „Verwerfen“ setzt den Treffer auf
 * „Verworfen“. Seit #304 auch die Knöpfe aus „Wartet auf dich“ auf der Seite „Bewerbungen“: „Abschicken“ mit Rückfrage
 * (Freigabe im Einzelfall, Bewerbungsfreigabe) und „Habe mich beworben“; mit `ziel=bewerbungen` geht es dorthin zurück.
 *
 * Nur für Konten, für die ein Admin das automatische Bewerben freigegeben hat, und nur an eigenen Treffern; sonst 404.
 * Gilt ein Sperrgrund (Bewerbungsvorbereitung::sperrgrund()), schickt ein POST am Knopf vorbei nichts an den Worker.
 */
final class AutomatischeBewerbungController extends AbstractController
{
    /** Wie das Feld „Verwerfgrund“ der Detailansicht */
    private const int VERWERFGRUND_HOECHSTLAENGE = 500;

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Bewerbungsvorbereitung $vorbereitung,
        private readonly Bewerbungsstandwechsel $wechsel,
        private readonly AutomatischeBewerbungRepository $bewerbungen,
        private readonly Bewerbungsfreigabe $freigabe,
        private readonly ClockInterface $uhr,
    ) {
    }

    #[Route('/treffer/{id}/bewerbung', name: 'automatische_bewerbung_abschnitt', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function abschnitt(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);

        return $this->render('automatische_bewerbung/abschnitt.html.twig', [
            'sichtung' => $sichtung,
            'automatische_bewerbung' => $this->vorbereitung->ansicht($sichtung),
        ]);
    }

    #[Route('/treffer/{id}/bewerbung/vorbereiten', name: 'automatische_bewerbung_vorbereiten', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function vorbereiten(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('automatische-bewerbung-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $sperrgrund = $this->vorbereitung->sperrgrund($sichtung);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);

            return $this->zurueck($sichtung);
        }
        $this->vorbereitung->anstossen($sichtung);
        $this->addFlash('erfolg', 'Die Bewerbung wird vorbereitet: Die KI schreibt den Mailtext, eine zweite KI prüft ihn. Das Ergebnis erscheint hier.');

        return $this->zurueck($sichtung);
    }

    /**
     * „Verwerfen“ an einer versandfertigen, wartenden oder im Probelauf verschickten Bewerbung (#303): setzt den Treffer
     * auf „Verworfen“, mit optionalem Verwerfgrund und im Verlauf; ein Verwerfen nur der Bewerbung gibt es nicht. Danach
     * geht sie nicht mehr raus (letzte Prüfung vor dem Versand), auch nicht nach dem Umschalten auf „Echt“.
     */
    #[Route('/treffer/{id}/bewerbung/verwerfen', name: 'automatische_bewerbung_verwerfen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function verwerfen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('automatische-bewerbung-verwerfen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $verwerfgrund = mb_substr(trim($request->request->getString('verwerfgrund')), 0, self::VERWERFGRUND_HOECHSTLAENGE);
        $this->wechsel->wechseln($sichtung, Bewerbungsstand::Verworfen, $verwerfgrund);
        $this->addFlash('erfolg', 'Der Treffer steht auf „Verworfen“; diese Bewerbung geht nicht mehr raus.');

        return $this->zurueck($sichtung, $request);
    }

    /**
     * Rückfrage vor „Abschicken“ (#304): Empfänger, gegebenenfalls „Freemail“, Grund des Wartens, Mängel und der Text, der
     * rausgehen würde. Gibt es den Knopf nicht (Bewerbungsfreigabe::sperrgrund()), geht es mit dem Grund zurück.
     */
    #[Route('/treffer/{id}/bewerbung/abschicken', name: 'automatische_bewerbung_abschicken', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function abschickenNachfragen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $bewerbung = $this->bewerbungen->vonSichtung($sichtung) ?? throw $this->createNotFoundException('Keine automatische Bewerbung.');
        $sperrgrund = $this->freigabe->sperrgrund($bewerbung);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);

            return $this->zurueck($sichtung, $request);
        }
        $empfaenger = (string) $this->freigabe->empfaenger($bewerbung);
        $text = (string) $this->freigabe->text($bewerbung);

        return $this->render('automatische_bewerbung/abschicken.html.twig', [
            'sichtung' => $sichtung,
            'bewerbung' => $bewerbung,
            'empfaenger' => $empfaenger,
            'freemail' => Bewerbungsadresssuche::istFreemail($empfaenger),
            'maengel' => $this->vorbereitung->maengel($bewerbung) ?? [],
            'text' => $text,
            'pruefsumme' => Bewerbungsvorbereitung::pruefsumme($text),
            'versand' => $jobsuchender->getVersand(),
            'naechster_versand' => Versandzeit::naechsterBeginn($this->uhr->now()),
            'versandzeit_jetzt' => Versandzeit::erlaubt($this->uhr->now()),
            'ziel' => $request->query->getString('ziel'),
        ]);
    }

    #[Route('/treffer/{id}/bewerbung/abschicken', name: 'automatische_bewerbung_abschicken_bestaetigen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function abschicken(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('automatische-bewerbung-abschicken-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $bewerbung = $this->bewerbungen->vonSichtung($sichtung) ?? throw $this->createNotFoundException('Keine automatische Bewerbung.');
        if ($this->freigabe->freigeben($bewerbung, $request->request->getString('pruefsumme'))) {
            $probelauf = 'probelauf' === $jobsuchender->getVersand()->value ? ' (im Probelauf an deine eigene Adresse)' : '';
            $jetzt = $this->uhr->now();
            $this->addFlash('erfolg', Versandzeit::erlaubt($jetzt)
                ? \sprintf('Freigegeben: Die Bewerbung geht innerhalb einer Minute raus%s, ohne Abstand zu anderen Bewerbungen und im Rahmen deiner Tagesgrenze; morgens erst ab der ersten Uhrzeit des Tages (zwischen 7:01 und 7:15 Uhr). Ist bis dahin 22 Uhr vorbei, geht sie am nächsten Morgen einzeln mit Abstand raus.', $probelauf)
                : \sprintf('Freigegeben: Die Bewerbung geht am %s einzeln mit den übrigen raus%s, ab einer zufälligen Uhrzeit zwischen 7:01 und 7:15 Uhr, mit Abstand und im Rahmen deiner Tagesgrenze.', Versandzeit::naechsterBeginn($jetzt)->format('d.m.Y'), $probelauf));
        } else {
            $this->addFlash('fehler', $this->freigabe->sperrgrund($bewerbung) ?? 'Das Anschreiben hat sich seit der Rückfrage geändert. Sieh es dir noch einmal an.');
        }

        return $this->zurueck($sichtung, $request);
    }

    /**
     * „Habe mich beworben“ an einer wartenden Bewerbung ohne Bewerbungsadresse (#304): Der Jobsuchende hat selbst über
     * das Portal, ein Formular oder seine eigene Mail abgeschickt; der Treffer steht danach auf „Beworben“ (mit Verlauf).
     */
    #[Route('/treffer/{id}/bewerbung/beworben', name: 'automatische_bewerbung_beworben', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function beworben(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('automatische-bewerbung-beworben-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $this->wechsel->wechseln($sichtung, Bewerbungsstand::Beworben);
        $this->addFlash('erfolg', \sprintf('„%s“ bei %s steht jetzt auf „Beworben“.', $sichtung->getStellenansicht()->getTitel(), $sichtung->getStellenansicht()->getFirma()));

        return $this->zurueck($sichtung, $request);
    }

    private function zurueck(Sichtung $sichtung, ?Request $request = null): RedirectResponse
    {
        if ('bewerbungen' === $request?->request->getString('ziel') || 'bewerbungen' === $request?->query->getString('ziel')) {
            return $this->redirect($this->generateUrl('bewerbungen').'#wartet-auf-dich', Response::HTTP_SEE_OTHER);
        }

        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#automatische-bewerbung', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }

        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }
}
