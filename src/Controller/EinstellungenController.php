<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeStand;
use App\Security\PasswortRegeln;
use App\Service\Bewerbung\Funkstille;
use App\Service\KiFreigabe\KiFreigabeAnfragen;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\Konto\Kontoloeschung;
use App\Service\Konto\KontouebersichtAbfrage;
use App\Service\Konto\Mailversand;
use App\Service\Konto\PasswortZuruecksetzung;
use App\Service\Konto\Zulassung;
use App\Service\Llm\ApiKeyHinterlegung;
use App\Service\Llm\ApiKeyNichtGespeichert;
use App\Service\Llm\Llm;
use App\Service\Registrierung;
use App\Service\Status\LlmVerbrauchsabfrage;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Tagesmail\Tagesmailtermin;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Einstellungen: für jeden Jobsuchenden der eigene API-Key und das eigene Tageslimit (ADR 0006), das Tageslimit für Anschreiben (#215), die KI-Freigabe
 * mit Zustimmung, Tageslimit und Beenden sowie ihre Anfrage (ADR 0008, #197, Aktionen im KiFreigabeController), „Passwort ändern“
 * (ADR 0007, E3) und die Übersicht zum eigenen Konto mit den eigenen LLM-Calls und den Quellenläufen der eigenen
 * Abfragen (ADR 0007, E4), der Einstieg zu „Konto löschen“ (KontoLoeschenController), die Tagesmail ein/aus mit „zuletzt geprüft“ und „letzte Tagesmail am“ (#260), die Tage bis zur Funkstille (#214), für Admins der Schalter „Registrierung offen/zu“.
 *
 * Alle Änderungen sind POST mit CSRF-Token; ein ungültiges Token ergibt 403. Geändert wird immer nur der
 * angemeldete Jobsuchende.
 */
final class EinstellungenController extends AbstractController
{
    /** Größter Wert der Spalten jobsuchender.tageslimit und jobsuchender.funkstille_tage (INT) */
    private const int TAGESLIMIT_HOECHSTENS = 2147483647;

    /**
     * Modell, für das der Kostenhinweis im Abschnitt API-Key gemessen ist (#205, Messung des PO vom 14.12.2026).
     * Steht in LLM_MODELL ein anderes, sagt der Hinweis, dass es andere Kosten hat.
     */
    private const string KOSTEN_GEMESSEN_FUER_MODELL = 'claude-haiku-5-5';

    public function __construct(
        private readonly Registrierung $registrierung,
        private readonly Zulassung $zulassung,
        private readonly ApiKeyHinterlegung $apiKeyHinterlegung,
        private readonly KontouebersichtAbfrage $kontouebersicht,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
        private readonly PasswortZuruecksetzung $passwortZuruecksetzung,
        private readonly Kontoloeschung $kontoloeschung,
        private readonly KiFreigaben $kiFreigaben,
        private readonly KiFreigabeAnfragen $kiFreigabeAnfragen,
        private readonly Llm $llm,
        private readonly Mailversand $mailversand,
        private readonly ClockInterface $uhr,
        #[Autowire(env: 'int:LLM_TAGESLIMIT')]
        private readonly int $standardTageslimit,
    ) {
    }

    #[Route('/einstellungen', name: 'einstellungen', methods: ['GET'])]
    public function anzeigen(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        return $this->render('einstellungen/anzeigen.html.twig', [
            'registrierung_offen' => $this->registrierung->istOffen(),
            'zulassung_pflicht' => $this->zulassung->istPflicht(),
            'api_key' => $this->apiKeyHinterlegung->stand($jobsuchender),
            'api_key_speicherbar' => $this->apiKeyHinterlegung->istEingerichtet(),
            'pruefungen_pro_stunde' => ApiKeyHinterlegung::PRUEFUNGEN_PRO_STUNDE,
            'llm_modell' => $llmModell = $this->llm->modell(),
            'kosten_fuer_anderes_modell' => self::KOSTEN_GEMESSEN_FUER_MODELL !== $llmModell,
            'tageslimit' => $jobsuchender->getTageslimit(),
            'tageslimit_anschreiben' => $jobsuchender->getTageslimitAnschreiben(),
            'standard_tageslimit_anschreiben' => $this->llm->standardTageslimitAnschreiben(),
            'funkstille_tage' => $jobsuchender->getFunkstilleTage(),
            'standard_funkstille_tage' => Funkstille::STANDARD_TAGE,
            'tagesmail_eingeschaltet_am' => $jobsuchender->getTagesmailEingeschaltetAm(),
            'tagesmail_zuletzt_geprueft_am' => $jobsuchender->getTagesmailZuletztGeprueftAm(),
            'letzte_tagesmail_am' => $jobsuchender->getLetzteTagesmailAm(),
            'tagesmail_stunde' => Tagesmailtermin::STUNDE,
            'tagesmail_mindest_score' => Tagesmailauswahl::STANDARD_MINDEST_SCORE,
            'mailversand_eingerichtet' => $this->mailversand->istEingerichtet(),
            'passwort_mindestlaenge' => PasswortRegeln::MINDESTLAENGE,
            'standard_tageslimit' => $this->standardTageslimit,
            'konto' => $this->kontouebersicht->abfragen($jobsuchender),
            'llm_tage' => LlmVerbrauchsabfrage::TAGE,
            'anzahl_quellenlaeufe' => KontouebersichtAbfrage::ANZAHL_QUELLENLAEUFE,
            'letzter_admin' => $this->kontoloeschung->istLetzterAdmin($jobsuchender),
            'loeschfrist_tage' => Jobsuchender::LOESCHFRIST_TAGE,
            'ki_freigabe' => $kiFreigabe = $this->kiFreigaben->offeneVon($jobsuchender),
            'ki_freigabe_stand' => $this->kiFreigaben->stand($kiFreigabe),
            'ki_freigabe_beendet' => $this->kiFreigaben->beendeteVon($jobsuchender),
            'ki_freigabe_anfrage' => $this->kiFreigabeAnfragen->stand($jobsuchender),
        ]);
    }

    #[Route('/einstellungen/api-key', name: 'einstellungen_api_key', methods: ['POST'])]
    public function apiKeySpeichern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('api-key-speichern', $request);

        try {
            $this->apiKeyHinterlegung->hinterlegen($jobsuchender, $request->request->getString('api_key'));
            $this->addFlash('erfolg', 'Der API-Key ist geprüft und verschlüsselt gespeichert.');
        } catch (ApiKeyNichtGespeichert $fehler) {
            $this->addFlash('fehler', $fehler->getMessage());
        }

        return $this->redirectToRoute('einstellungen', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/einstellungen/api-key/loeschen', name: 'einstellungen_api_key_loeschen', methods: ['POST'])]
    public function apiKeyLoeschen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('api-key-loeschen', $request);

        $this->apiKeyHinterlegung->loeschen($jobsuchender);
        // Bei zugestimmter KI-Freigabe springt der Key des Admins ein (ADR 0008, F1)
        $this->addFlash('erfolg', match ($this->kiFreigaben->stand($this->kiFreigaben->offeneVon($jobsuchender))) {
            KiFreigabeStand::Aktiv => 'Der API-Key ist gelöscht. Vorhandene Bewertungen bleiben. Neue Treffer bewertet der Jobfinder weiter über die KI-Freigabe des Betreibers, bis du sie beendest.',
            KiFreigabeStand::Ruht => 'Der API-Key ist gelöscht. Vorhandene Bewertungen bleiben. Deine KI-Freigabe ruht gerade; sobald der Key des Betreibers wieder bereit ist, bewertet der Jobfinder darüber neue Treffer, bis du sie beendest.',
            default => 'Der API-Key ist gelöscht. Vorhandene Bewertungen bleiben, neue kommen keine hinzu.',
        });

        return $this->redirectToRoute('einstellungen', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/einstellungen/tageslimit', name: 'einstellungen_tageslimit', methods: ['POST'])]
    public function tageslimitSpeichern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('tageslimit-speichern', $request);

        $eingabe = trim($request->request->getString('tageslimit'));
        if ('' === $eingabe) {
            $tageslimit = null;
        } else {
            // Nur Ziffern (auch mit führender 0). Ohne fachliche Obergrenze (Q3); die Grenze ist nur die der
            // Datenbankspalte (INT)
            $tageslimit = 1 === preg_match('/^\d{1,10}$/', $eingabe) ? (int) $eingabe : null;
            if (null === $tageslimit || $tageslimit > self::TAGESLIMIT_HOECHSTENS) {
                $this->addFlash('fehler', 'Das Tageslimit ist eine ganze Zahl ab 0 (leer = Standard). Nichts geändert.');

                return $this->redirectToRoute('einstellungen', status: Response::HTTP_SEE_OTHER);
            }
        }

        $jobsuchender->setTageslimit($tageslimit);
        $this->entityManager->flush();
        $this->addFlash('erfolg', null === $tageslimit
            ? \sprintf('Das Tageslimit ist wieder der Standard (%d Calls pro Tag).', $this->standardTageslimit)
            : \sprintf('Das Tageslimit ist gespeichert: %d Calls pro Tag.', $tageslimit));

        return $this->redirectToRoute('einstellungen', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Eigenes Tageslimit für Anschreiben (#215, Konzept § 4.11): ganze Zahl ab 0, leer = Standard
     * LLM_TAGESLIMIT_ANSCHREIBEN. Zählt getrennt vom Tageslimit oben.
     */
    #[Route('/einstellungen/tageslimit-anschreiben', name: 'einstellungen_tageslimit_anschreiben', methods: ['POST'])]
    public function tageslimitAnschreibenSpeichern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('tageslimit-anschreiben-speichern', $request);

        $eingabe = trim($request->request->getString('tageslimit_anschreiben'));
        $tageslimit = null;
        if ('' !== $eingabe) {
            $tageslimit = 1 === preg_match('/^\d{1,10}$/', $eingabe) ? (int) $eingabe : null;
            if (null === $tageslimit || $tageslimit > self::TAGESLIMIT_HOECHSTENS) {
                $this->addFlash('fehler', 'Das Tageslimit für Anschreiben ist eine ganze Zahl ab 0 (leer = Standard). Nichts geändert.');

                return $this->redirectToRoute('einstellungen', ['_fragment' => 'tageslimit-anschreiben'], Response::HTTP_SEE_OTHER);
            }
        }

        $jobsuchender->setTageslimitAnschreiben($tageslimit);
        $this->entityManager->flush();
        $this->addFlash('erfolg', null === $tageslimit
            ? \sprintf('Das Tageslimit für Anschreiben ist wieder der Standard (%d Calls für Entwürfe und Überarbeitungen pro Tag).', $this->llm->standardTageslimitAnschreiben())
            : \sprintf('Das Tageslimit für Anschreiben ist gespeichert: %d Calls für Entwürfe und Überarbeitungen pro Tag.', $tageslimit));

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'tageslimit-anschreiben'], Response::HTTP_SEE_OTHER);
    }

    /**
     * Tagesmail ein- oder ausschalten (#260, Konzept § 4.8). Beim Einschalten zählt der Zeitpunkt: Die Tagesmail prüft
     * nur Treffer ab dann; ist sie schon an, bleibt der frühere Zeitpunkt.
     */
    #[Route('/einstellungen/tagesmail', name: 'einstellungen_tagesmail', methods: ['POST'])]
    public function tagesmailSchalten(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('tagesmail-schalten', $request);

        if ('1' === $request->request->getString('eingeschaltet')) {
            $jetzt = $this->uhr->now();
            $war = $jobsuchender->istTagesmailEingeschaltet();
            $jobsuchender->tagesmailEinschalten($jetzt);
            $this->addFlash('erfolg', $war ? 'Die Tagesmail war schon eingeschaltet.' : \sprintf(
                'Tagesmail eingeschaltet. Sie meldet Treffer, die ab jetzt entstehen; die erste kommt frühestens %s um %d Uhr, wenn es etwas zu melden gibt.',
                Tagesmailtermin::fuer($jetzt)->istErreicht($jetzt) ? 'morgen' : 'heute',
                Tagesmailtermin::STUNDE,
            ));
        } else {
            $jobsuchender->tagesmailAusschalten();
            $this->addFlash('erfolg', 'Tagesmail ausgeschaltet.');
        }
        $this->entityManager->flush();

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'tagesmail'], Response::HTTP_SEE_OTHER);
    }

    /**
     * Tage bis zum Hinweis auf Funkstille (#214, Konzept § 4.11): ganze Zahl ab 1, leer = Standard 14.
     */
    #[Route('/einstellungen/funkstille', name: 'einstellungen_funkstille', methods: ['POST'])]
    public function funkstilleSpeichern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('funkstille-speichern', $request);

        $eingabe = trim($request->request->getString('funkstille_tage'));
        // Nur Ziffern (auch mit führender 0); die Grenze nach oben ist nur die der Datenbankspalte (INT)
        $tage = '' === $eingabe ? Funkstille::STANDARD_TAGE : (1 === preg_match('/^\d{1,10}$/', $eingabe) ? (int) $eingabe : 0);
        if ($tage < 1 || $tage > self::TAGESLIMIT_HOECHSTENS) {
            $this->addFlash('fehler', 'Die Tage bis zur Funkstille sind eine ganze Zahl ab 1 (leer = Standard). Nichts geändert.');

            return $this->redirectToRoute('einstellungen', ['_fragment' => 'funkstille'], Response::HTTP_SEE_OTHER);
        }

        $jobsuchender->setFunkstilleTage($tage);
        $this->entityManager->flush();
        $this->addFlash('erfolg', \sprintf('Gespeichert: Funkstille nach %d %s.', $tage, 1 === $tage ? 'Tag' : 'Tagen'));

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'funkstille'], Response::HTTP_SEE_OTHER);
    }

    /**
     * „Passwort ändern“ mit altem und neuem Passwort (Konzept § 4.1). Die Sitzung, in der das geschieht, bleibt
     * angemeldet; alle anderen Sitzungen des Kontos enden mit dem neuen Passwort (Jobsuchender::__serialize), und
     * offene Links „Passwort zurücksetzen“ gelten nicht mehr.
     */
    #[Route('/einstellungen/passwort', name: 'einstellungen_passwort', methods: ['POST'])]
    public function passwortAendern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('passwort-aendern', $request);

        $neu = $request->request->getString('neues_passwort');
        $fehler = null;
        if (!$this->passwordHasher->isPasswordValid($jobsuchender, $request->request->getString('altes_passwort'))) {
            $fehler = 'Das alte Passwort stimmt nicht.';
        } elseif (\count($verstoesse = $this->validator->validate($neu, PasswortRegeln::constraints())) > 0) {
            $fehler = (string) $verstoesse->get(0)->getMessage();
        } elseif ($neu !== $request->request->getString('neues_passwort_wiederholung')) {
            $fehler = 'Die neuen Passwörter stimmen nicht überein.';
        }
        if (null !== $fehler) {
            $this->addFlash('fehler', $fehler.' Nichts geändert.');

            return $this->redirectToRoute('einstellungen', ['_fragment' => 'passwort'], Response::HTTP_SEE_OTHER);
        }

        $this->entityManager->wrapInTransaction(function () use ($jobsuchender, $neu): void {
            $jobsuchender->setPasswort($this->passwordHasher->hashPassword($jobsuchender, $neu));
            $this->passwortZuruecksetzung->linksVerwerfen($jobsuchender);
        });
        $this->addFlash('erfolg', 'Dein Passwort ist geändert. Auf anderen Geräten bist du abgemeldet.');

        return $this->redirectToRoute('einstellungen', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/einstellungen/registrierung', name: 'einstellungen_registrierung', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function registrierungSchalten(Request $request): Response
    {
        // Bewusst nicht per #[IsCsrfTokenValid]: Das Attribut läuft vor #[IsGranted] und
        // leitet bei ungültigem Token auf die Anmeldung um, statt mit 403 abzulehnen.
        $this->csrfPruefen('registrierung-schalten', $request);

        if ('1' === $request->request->get('offen')) {
            $this->registrierung->oeffnen();
            $this->addFlash('erfolg', 'Die Registrierung ist jetzt offen.');
        } else {
            $this->registrierung->schliessen();
            $this->addFlash('erfolg', 'Die Registrierung ist jetzt zu.');
        }

        return $this->redirectToRoute('einstellungen', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Admin-Schalter „Neue Konten müssen zugelassen werden“ (#198). Wartende Konten bleiben beim Ausschalten wartend.
     */
    #[Route('/einstellungen/zulassung', name: 'einstellungen_zulassung', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function zulassungSchalten(Request $request): Response
    {
        $this->csrfPruefen('zulassung-schalten', $request);

        $an = '1' === $request->request->get('an');
        $this->zulassung->pflichtSchalten($an);
        $this->addFlash('erfolg', $an
            ? 'Neue Konten müssen jetzt zugelassen werden.'
            : 'Neue Konten sind jetzt mit der Bestätigung der E-Mail zugelassen. Schon wartende Konten warten weiter.');

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'registrierung'], Response::HTTP_SEE_OTHER);
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
