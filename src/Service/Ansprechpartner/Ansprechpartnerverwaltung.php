<?php

declare(strict_types=1);

namespace App\Service\Ansprechpartner;

use App\Entity\Ansprechpartner;
use App\Entity\Sichtung;
use App\Repository\AnsprechpartnerRepository;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Ansprechpartner an Treffern (Konzept § 4.11, #213): anlegen, ändern, auflisten.
 *
 * Name, Rolle, E-Mail und Telefon sind Daten Dritter und stehen nur verschlüsselt in der Datenbank, mit demselben
 * Verfahren und Server-Schlüssel wie Dokumente und Lebenslauf (`sodium_crypto_secretbox` mit LLM_KEY_SCHLUESSEL,
 * ADR 0006, ADR 0010 B3). Ohne den Schlüssel lässt sich nichts speichern; lässt sich ein Ansprechpartner nicht
 * entschlüsseln, steht er ohne Angaben in der Liste und lässt sich nur löschen. Ob der Treffer dem Jobsuchenden
 * gehört, prüft der Aufrufer.
 */
final readonly class Ansprechpartnerverwaltung
{
    public function __construct(
        private AnsprechpartnerRepository $ansprechpartner,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Ob ein gültiger LLM_KEY_SCHLUESSEL gesetzt ist; ohne ihn lässt sich kein Ansprechpartner speichern.
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * Speichert einen neuen Ansprechpartner verschlüsselt.
     *
     * @param AnsprechpartnerAngaben $angaben geprüft (Name nicht leer)
     *
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function anlegen(Sichtung $sichtung, AnsprechpartnerAngaben $angaben): Ansprechpartner
    {
        [$name, $rolle, $email, $telefon] = $this->verschluesselt($angaben);
        $ansprechpartner = new Ansprechpartner($sichtung, $name, $rolle, $email, $telefon, $this->clock->now());
        $this->entityManager->persist($ansprechpartner);
        $this->entityManager->flush();

        return $ansprechpartner;
    }

    /**
     * Ersetzt die Angaben eines Ansprechpartners.
     *
     * @param AnsprechpartnerAngaben $angaben geprüft (Name nicht leer)
     *
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts geändert
     */
    public function aendern(Ansprechpartner $ansprechpartner, AnsprechpartnerAngaben $angaben): void
    {
        $ansprechpartner->aendern(...$this->verschluesselt($angaben));
        $this->entityManager->flush();
    }

    /**
     * Die entschlüsselten Angaben, etwa für das Formular „Bearbeiten“.
     *
     * @throws AnsprechpartnerNichtEntschluesselbar
     */
    public function angaben(Ansprechpartner $ansprechpartner): AnsprechpartnerAngaben
    {
        try {
            $angaben = new AnsprechpartnerAngaben();
            $angaben->name = $this->verschluesselung->entschluesseln($ansprechpartner->getName());
            $angaben->rolle = $this->entschluesseltOderNull($ansprechpartner->getRolle());
            $angaben->email = $this->entschluesseltOderNull($ansprechpartner->getEmail());
            $angaben->telefon = $this->entschluesseltOderNull($ansprechpartner->getTelefon());
        } catch (ApiKeyNichtEntschluesselbar $e) {
            throw new AnsprechpartnerNichtEntschluesselbar($e->getMessage(), previous: $e);
        }

        return $angaben;
    }

    /**
     * Die Ansprechpartner eines Treffers in der Reihenfolge des Anlegens, entschlüsselt; nicht entschlüsselbare ohne
     * Angaben.
     *
     * @return list<Ansprechpartnereintrag>
     */
    public function liste(Sichtung $sichtung): array
    {
        return array_map($this->eintrag(...), $this->ansprechpartner->vonSichtung($sichtung));
    }

    public function eintrag(Ansprechpartner $ansprechpartner): Ansprechpartnereintrag
    {
        $id = $ansprechpartner->getId() ?? throw new \LogicException('Der Ansprechpartner ist noch nicht gespeichert.');
        try {
            $angaben = $this->angaben($ansprechpartner);
        } catch (AnsprechpartnerNichtEntschluesselbar) {
            return new Ansprechpartnereintrag($id, null, null, null, null, $ansprechpartner->istAusAnzeige());
        }

        return new Ansprechpartnereintrag($id, $angaben->name, $angaben->rolle, $angaben->email, $angaben->telefon, $ansprechpartner->istAusAnzeige());
    }

    /**
     * Name, Rolle, E-Mail und Telefon einzeilig und verschlüsselt; leere Angaben werden null.
     *
     * @return array{string, ?string, ?string, ?string}
     *
     * @throws ServerSchluesselFehlt
     */
    private function verschluesselt(AnsprechpartnerAngaben $angaben): array
    {
        if (!$this->istEingerichtet()) {
            throw new ServerSchluesselFehlt();
        }
        $name = self::einzeilig($angaben->name) ?? throw new \InvalidArgumentException('Ein Ansprechpartner braucht einen Namen.');

        return [
            $this->verschluesselung->verschluesseln($name),
            $this->verschluesseltOderNull(self::einzeilig($angaben->rolle)),
            $this->verschluesseltOderNull(self::einzeilig($angaben->email)),
            $this->verschluesseltOderNull(self::einzeilig($angaben->telefon)),
        ];
    }

    private function verschluesseltOderNull(?string $klartext): ?string
    {
        return null === $klartext ? null : $this->verschluesselung->verschluesseln($klartext);
    }

    /**
     * @throws ApiKeyNichtEntschluesselbar
     */
    private function entschluesseltOderNull(?string $verschluesselt): ?string
    {
        return null === $verschluesselt ? null : $this->verschluesselung->entschluesseln($verschluesselt);
    }

    /**
     * Zeilenumbrüche und Tabs werden zu Leerzeichen, mehrere Leerzeichen zu einem, außen keine; leer wird null.
     */
    private static function einzeilig(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x08\x0E-\x1F\x7F]/u', '', mb_scrub($text ?? '', 'UTF-8'))));

        return '' === $text ? null : $text;
    }
}
