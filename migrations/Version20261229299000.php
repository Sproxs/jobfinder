<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Entity\Anzeige;
use App\Service\Arbeitnow\ArbeitnowNormalisierung;
use App\Service\Arbeitnow\UnbrauchbareArbeitnowAnzeige;
use App\Service\Ba\BaGehalt;
use App\Service\Ba\BaNormalisierung;
use App\Service\Ba\UnbrauchbareBaAnzeige;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Erkannte Bewerbungsadressen an der Anzeige (#299, Konzept § 4.12, § 5; vom PO am 29.12.2026 entschieden):
 * `anzeige.bewerbungsadressen`, verschlüsselt mit LLM_KEY_SCHLUESSEL wie Ansprechpartner. Die Migration füllt sie für den
 * Bestand so, wie die Zuordnung es bei neuen Anzeigen tut (Bewerbungsadressenablage): je Anzeige aus ihrem Text, bei
 * privaten Anzeigen (manuell, aus Mails) aus ihrer Beschreibung, bei der BA und bei Arbeitnow aus den Rohdaten, gelesen
 * wie beim Einsammeln. Anzeigen ohne Text und anderer Quellen bleiben leer.
 *
 * Ohne gültigen LLM_KEY_SCHLUESSEL legt sie nur die Spalte an; die Detailansicht liest die Adressen dann aus dem Text,
 * und neue Anzeigen bekommen auch keine (Bewerbungsadressenablage). Mit der Version davor verträglich (Konzept § 4.10):
 * nur eine neue Spalte, die NULL sein darf; vorhandene Werte ändert sie nicht.
 */
final class Version20261229299000 extends AbstractMigration
{
    private const int STAPEL = 500;

    public function getDescription(): string
    {
        return 'Anzeige: erkannte Bewerbungsadressen, verschlüsselt, samt Bestand (#299)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD bewerbungsadressen TEXT DEFAULT NULL');

        $wert = $_SERVER['LLM_KEY_SCHLUESSEL'] ?? $_ENV['LLM_KEY_SCHLUESSEL'] ?? getenv('LLM_KEY_SCHLUESSEL');
        $ablage = new Bewerbungsadressenablage(new Bewerbungsadresssuche(), new ApiKeyVerschluesselung(\is_string($wert) ? $wert : ''));
        if (!$ablage->istEingerichtet()) {
            $this->write('LLM_KEY_SCHLUESSEL fehlt oder ist ungültig: Bewerbungsadressen des Bestands werden nicht gespeichert.');

            return;
        }

        $ba = new BaNormalisierung(new BaGehalt());
        $arbeitnow = new ArbeitnowNormalisierung();
        $letzte = 0;
        do {
            $zeilen = $this->connection->fetchAllAssociative(
                'SELECT id, quelle, beschreibung, rohdaten FROM anzeige WHERE id > :letzte ORDER BY id LIMIT '.self::STAPEL,
                ['letzte' => $letzte],
            );
            foreach ($zeilen as $zeile) {
                $id = $zeile['id'];
                $quelle = $zeile['quelle'];
                if (!\is_int($id) || !\is_string($quelle)) {
                    throw new \UnexpectedValueException('Unerwartete Zeile in anzeige.');
                }
                $letzte = $id;
                $text = self::text($quelle, $zeile['beschreibung'], $zeile['rohdaten'], $ba, $arbeitnow);
                if (null === $text || '' === trim($text)) {
                    continue;
                }
                $this->addSql('UPDATE anzeige SET bewerbungsadressen = :bewerbungsadressen WHERE id = :id', [
                    'bewerbungsadressen' => $ablage->verschluesselt($text),
                    'id' => $id,
                ]);
            }
        } while (self::STAPEL === \count($zeilen));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP bewerbungsadressen');
    }

    /**
     * Der Text der Anzeige, wie die Zuordnung ihn beim Einsammeln bekäme (NormalisierteAnzeige::$beschreibung).
     */
    private static function text(string $quelle, mixed $beschreibung, mixed $rohdatenJson, BaNormalisierung $ba, ArbeitnowNormalisierung $arbeitnow): ?string
    {
        if (Anzeige::istPrivateQuelle($quelle)) {
            return \is_string($beschreibung) ? $beschreibung : null;
        }
        $rohdaten = \is_string($rohdatenJson) ? json_decode($rohdatenJson, true) : null;
        if (!\is_array($rohdaten)) {
            return null;
        }
        try {
            if (BaNormalisierung::QUELLE === $quelle) {
                $suche = $rohdaten['suche'] ?? null;
                $details = $rohdaten['details'] ?? null;

                if (!\is_array($suche) || (null !== $details && !\is_array($details))) {
                    return null;
                }

                return $ba->normalisieren($suche, $details)->beschreibung;
            }
            if (ArbeitnowNormalisierung::QUELLE === $quelle) {
                $eintrag = $rohdaten['eintrag'] ?? null;

                return \is_array($eintrag) ? $arbeitnow->normalisieren($eintrag)->beschreibung : null;
            }
        } catch (UnbrauchbareBaAnzeige|UnbrauchbareArbeitnowAnzeige) {
            return null;
        }

        return null;
    }
}
