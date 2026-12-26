<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeAnfrage;
use App\Entity\KiFunktion;
use App\Repository\JobsuchenderRepository;
use App\Service\KiFreigabe\FremdeKiFreigabe;
use App\Service\KiFreigabe\GleichzeitigeKiFreigabe;
use App\Service\KiFreigabe\KiFreigabeAnfragen;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\KiFreigabe\KiFreigabeSchaltung;
use App\Service\Konto\KontenlisteAbfrage;
use App\Service\Konto\Zulassung;
use App\Service\Status\LlmVerbrauchsabfrage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Kontenliste, nur für Admins wie die Statusseite (#195, Konzept § 4.7, ADR 0007 E4): zugelassene Konten außerhalb der
 * Löschfrist mit Zustand des API-Keys, LLM-Calls und „zuletzt aktiv“. Dazu je Konto die KI-Freigabe mit einem Schalter
 * je Funktion und dem gemeinsamen Tageslimit (#196, #287, ADR 0008): POST mit CSRF-Token (ungültig → 403). Für das eigene Konto gibt es keinen Schalter, und
 * ein Admin ändert nur seine eigenen Freigaben. Offene Anfragen der KI-Freigabe stehen oben (#197); ein Admin gibt
 * sie mit dem Schalter frei oder lehnt sie ab (POST mit CSRF-Token, ohne Mail).
 */
#[IsGranted('ROLE_ADMIN')]
final class KontenController extends AbstractController
{
    /** Größter Wert der Spalte ki_freigabe.tageslimit (INT) */
    private const int TAGESLIMIT_HOECHSTENS = 2147483647;

    public function __construct(
        private readonly KontenlisteAbfrage $kontenliste,
        private readonly KiFreigaben $kiFreigaben,
        private readonly JobsuchenderRepository $jobsuchende,
        private readonly Zulassung $zulassung,
        private readonly KiFreigabeAnfragen $anfragen,
    ) {
    }

    #[Route('/konten', name: 'konten', methods: ['GET'])]
    public function liste(#[CurrentUser] Jobsuchender $admin): Response
    {
        return $this->render('konten/liste.html.twig', [
            'konten' => $this->kontenliste->abfragen($admin),
            'wartende' => $this->jobsuchende->wartende(),
            'zulassungsfrist_tage' => Jobsuchender::ZULASSUNGSFRIST_TAGE,
            'llm_tage' => LlmVerbrauchsabfrage::TAGE,
            'standard_tageslimit' => $this->kiFreigaben->standardTageslimit(),
            'funktionen' => KiFunktion::cases(),
        ]);
    }

    #[Route('/konten/{id}/ki-freigabe', name: 'konten_ki_freigabe', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function kiFreigabeSchalten(int $id, Request $request, #[CurrentUser] Jobsuchender $admin): Response
    {
        if (!$this->isCsrfTokenValid('ki-freigabe-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $jobsuchender = $this->konto($id, $admin);

        $funktionen = KiFunktion::ausWerten($request->request->all('funktionen'));
        $eingabe = trim($request->request->getString('tageslimit'));
        $tageslimit = '' === $eingabe ? $this->kiFreigaben->standardTageslimit() : (1 === preg_match('/^\d{1,10}$/', $eingabe) ? (int) $eingabe : -1);
        if ([] !== $funktionen && ($tageslimit < 0 || $tageslimit > self::TAGESLIMIT_HOECHSTENS)) {
            $this->addFlash('fehler', 'Das Tageslimit ist eine ganze Zahl ab 0. Nichts geändert.');

            return $this->zurListe($id);
        }

        try {
            $schaltung = $this->kiFreigaben->schalten($admin, $jobsuchender, $funktionen, max(0, $tageslimit));
        } catch (FremdeKiFreigabe $fehler) {
            throw $this->createAccessDeniedException($fehler->getMessage());
        } catch (GleichzeitigeKiFreigabe $fehler) {
            $this->addFlash('fehler', $fehler->getMessage());

            return $this->zurListe($id);
        }

        $email = $jobsuchender->getEmail();
        $ohneMail = ' Der Mailversand ist nicht eingerichtet, deshalb ging keine Mail an den Jobsuchenden raus.';
        $erteilt = KiFunktion::aufzaehlen($schaltung->funktionen);
        match ($schaltung->art) {
            KiFreigabeSchaltung::ERTEILT => $this->addFlash('erfolg', $schaltung->angefragt
                ? \sprintf('KI-Freigabe für %s erteilt: %s (Tageslimit %d). Sie ist sofort aktiv, weil der Jobsuchende sie angefragt hat.', $email, $erteilt, $tageslimit)
                    .($schaltung->mailVerschickt ? ' Er bekommt eine Mail.' : $ohneMail)
                : \sprintf('KI-Freigabe für %s erteilt: %s (Tageslimit %d). Sie wirkt, sobald der Jobsuchende zustimmt.', $email, $erteilt, $tageslimit)
                    .($schaltung->mailVerschickt ? ' Eine Mail mit dem Link zur Zustimmung ist unterwegs.' : $ohneMail)),
            KiFreigabeSchaltung::GEAENDERT => $this->addFlash('erfolg', self::aenderung($email, $schaltung, $tageslimit)),
            KiFreigabeSchaltung::AUSGESCHALTET => $this->addFlash('erfolg', \sprintf('Keine Funktion mehr angehakt: KI-Freigabe für %s beendet; über deinen Key finden für das Konto keine Calls mehr statt.', $email)
                .($schaltung->mailVerschickt ? ' Der Jobsuchende bekommt eine kurze Mail.' : $ohneMail)),
            default => $this->addFlash('fehler', \sprintf('Keine Funktion angehakt: Für %s ist nichts freigegeben, und es ging keine Mail raus.', $email)),
        };

        return $this->zurListe($id);
    }

    /**
     * Die Meldung nach dem Ändern einer offenen Freigabe (#287): was dazukam, was wegfiel, das Tageslimit; ohne Mail.
     */
    private static function aenderung(string $email, KiFreigabeSchaltung $schaltung, int $tageslimit): string
    {
        $teile = [];
        if ([] !== $schaltung->dazu) {
            $teile[] = \sprintf('%s %s dazu (wartet auf die Zustimmung des Jobsuchenden)', KiFunktion::aufzaehlen($schaltung->dazu), 1 === \count($schaltung->dazu) ? 'kommt' : 'kommen');
        }
        if ([] !== $schaltung->weg) {
            $teile[] = \sprintf('%s %s weg', KiFunktion::aufzaehlen($schaltung->weg), 1 === \count($schaltung->weg) ? 'fällt' : 'fallen');
        }
        if ($schaltung->tageslimitGeaendert) {
            $teile[] = \sprintf('das Tageslimit ist jetzt %d', $tageslimit);
        }
        if ([] === $teile) {
            return \sprintf('KI-Freigabe für %s unverändert: %s (Tageslimit %d).', $email, KiFunktion::aufzaehlen($schaltung->funktionen), $tageslimit);
        }

        return \sprintf('KI-Freigabe für %s geändert: %s. Der Jobsuchende bekommt dazu keine Mail, er sieht es in der App.', $email, implode('; ', $teile));
    }

    /**
     * „Zulassen“ (#198): setzt „zugelassen am“, schickt dem Jobsuchenden eine Mail und holt das Sichten nach.
     */
    #[Route('/konten/{id}/zulassen', name: 'konten_zulassen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function zulassen(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('konto-zulassen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $ergebnis = $this->zulassung->zulassen($id);
        if (null === $ergebnis) {
            throw $this->createNotFoundException('Dieses Konto wartet nicht auf die Zulassung.');
        }

        $this->addFlash('erfolg', \sprintf('%s ist zugelassen.', $ergebnis->email).($ergebnis->mailVerschickt
            ? ' Der Jobsuchende bekommt eine Mail.'
            : ' Der Mailversand ist nicht eingerichtet, deshalb ging keine Mail an den Jobsuchenden raus.'));

        return $this->redirectToRoute('konten', ['_fragment' => 'warten-auf-zulassung'], Response::HTTP_SEE_OTHER);
    }

    /**
     * „Ablehnen“ (#198): Die Rückfrage ist eine eigene Seite; erst ihr Knopf (POST mit CSRF) löscht das wartende Konto
     * sofort endgültig, ohne Löschfrist, und schickt dem Jobsuchenden eine kurze Mail.
     */
    #[Route('/konten/{id}/ablehnen', name: 'konten_ablehnen', requirements: ['id' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    public function ablehnen(int $id, Request $request): Response
    {
        if ($request->isMethod('GET')) {
            $konto = $this->jobsuchende->find($id);
            if (null === $konto || !$konto->istWartend() || $konto->istInLoeschfrist()) {
                throw $this->createNotFoundException('Dieses Konto wartet nicht auf die Zulassung.');
            }

            return $this->render('konten/ablehnen.html.twig', ['konto' => $konto]);
        }

        if (!$this->isCsrfTokenValid('konto-ablehnen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $ergebnis = $this->zulassung->ablehnen($id);
        if (null === $ergebnis) {
            throw $this->createNotFoundException('Dieses Konto wartet nicht auf die Zulassung.');
        }

        $this->addFlash('erfolg', \sprintf('%s ist abgelehnt und endgültig gelöscht.', $ergebnis->email).($ergebnis->mailVerschickt
            ? ' Der Jobsuchende bekommt eine kurze Mail.'
            : ' Der Mailversand ist nicht eingerichtet, deshalb ging keine Mail an den Jobsuchenden raus.'));

        return $this->redirectToRoute('konten', ['_fragment' => 'warten-auf-zulassung'], Response::HTTP_SEE_OTHER);
    }

    /**
     * Lehnt die offene Anfrage der KI-Freigabe ab (#197), ohne Mail. Danach kann der Jobsuchende frühestens nach
     * 30 Tagen erneut anfragen.
     */
    #[Route('/konten/{id}/ki-freigabe-anfrage/ablehnen', name: 'konten_ki_freigabe_anfrage_ablehnen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function kiFreigabeAnfrageAblehnen(int $id, Request $request, #[CurrentUser] Jobsuchender $admin): Response
    {
        if (!$this->isCsrfTokenValid('ki-freigabe-anfrage-ablehnen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $jobsuchender = $this->konto($id, $admin);

        if ($this->anfragen->ablehnen($jobsuchender)) {
            $this->addFlash('erfolg', \sprintf('Anfrage der KI-Freigabe von %s abgelehnt; der Jobsuchende bekommt keine Mail und kann frühestens in %d Tagen erneut anfragen.', $jobsuchender->getEmail(), KiFreigabeAnfrage::SPERRE_TAGE));
        } else {
            $this->addFlash('fehler', \sprintf('Von %s gibt es keine offene Anfrage (mehr); nichts geändert.', $jobsuchender->getEmail()));
        }

        return $this->zurListe($id);
    }

    /**
     * Das Konto, an dem ein Admin schaltet: zugelassen (#198), außerhalb der Löschfrist und nicht sein eigenes.
     */
    private function konto(int $id, Jobsuchender $admin): Jobsuchender
    {
        $jobsuchender = $this->jobsuchende->find($id);
        if (null === $jobsuchender || !$jobsuchender->istZugelassen() || $jobsuchender->istInLoeschfrist()) {
            throw $this->createNotFoundException('Dieses Konto gibt es nicht.');
        }
        if ($jobsuchender->getId() === $admin->getId()) {
            throw $this->createAccessDeniedException('Für das eigene Konto gibt es keine KI-Freigabe.');
        }

        return $jobsuchender;
    }

    private function zurListe(int $id): Response
    {
        return $this->redirectToRoute('konten', ['_fragment' => 'konto-'.$id], Response::HTTP_SEE_OTHER);
    }
}
