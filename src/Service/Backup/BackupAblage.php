<?php

declare(strict_types=1);

namespace App\Service\Backup;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Das Verzeichnis mit den Dumps (im Docker-Setup das Volume `backups`, siehe compose.yaml).
 * Dateien heißen `jobfinder-<Datum>-<Uhrzeit>.dump`; nach dem Namen sortiert ist die neueste vorn.
 * Andere Dateien im Verzeichnis werden nie angefasst.
 */
final readonly class BackupAblage
{
    /** Dateiname eines wöchentlichen Backups als regulärer Ausdruck ohne Anker und Begrenzer (auch für rclone) */
    public const string NAMENSMUSTER = 'jobfinder-\d{4}-\d{2}-\d{2}-\d{6}\.dump';

    private const string MUSTER = '/^'.self::NAMENSMUSTER.'$/';

    private string $verzeichnis;

    public function __construct(
        #[Autowire(env: 'resolve:BACKUP_VERZEICHNIS')]
        string $verzeichnis,
    ) {
        $this->verzeichnis = rtrim($verzeichnis, '/');
    }

    public function verzeichnis(): string
    {
        return $this->verzeichnis;
    }

    /**
     * Pfad für eine neue Sicherung zum angegebenen Zeitpunkt; legt das Verzeichnis bei Bedarf an.
     */
    public function neueDatei(\DateTimeImmutable $zeitpunkt): string
    {
        return $this->verzeichnisAnlegen().'/'.self::dateiname($zeitpunkt);
    }

    /**
     * Legt das Verzeichnis bei Bedarf an und gibt es zurück.
     */
    public function verzeichnisAnlegen(): string
    {
        if (!is_dir($this->verzeichnis) && !@mkdir($this->verzeichnis, 0o775, true) && !is_dir($this->verzeichnis)) {
            throw new \RuntimeException(\sprintf('Backup-Verzeichnis %s lässt sich nicht anlegen.', $this->verzeichnis));
        }

        return $this->verzeichnis;
    }

    /**
     * Ob der Name zum Muster der wöchentlichen Backups passt.
     */
    public static function istBackupName(string $datei): bool
    {
        return 1 === preg_match(self::MUSTER, $datei);
    }

    public static function dateiname(\DateTimeImmutable $zeitpunkt): string
    {
        return 'jobfinder-'.$zeitpunkt->format('Y-m-d-His').'.dump';
    }

    /**
     * Namen aller Sicherungen, neueste zuerst.
     *
     * @return list<string>
     */
    public function backups(): array
    {
        if (!is_dir($this->verzeichnis)) {
            return [];
        }

        $dateien = array_values(array_filter(
            scandir($this->verzeichnis) ?: [],
            fn (string $datei): bool => self::istBackupName($datei) && is_file($this->verzeichnis.'/'.$datei),
        ));
        rsort($dateien, \SORT_STRING);

        return $dateien;
    }

    /**
     * Löscht alle Sicherungen außer den neuesten `$behalten`.
     *
     * @return list<string> Namen der gelöschten Dateien, neueste zuerst
     */
    public function aufraeumen(int $behalten): array
    {
        $zuLoeschen = \array_slice($this->backups(), $behalten);

        foreach ($zuLoeschen as $datei) {
            if (!unlink($this->verzeichnis.'/'.$datei)) {
                throw new \RuntimeException(\sprintf('Altes Backup %s lässt sich nicht löschen.', $datei));
            }
        }

        return $zuLoeschen;
    }

    /**
     * Findet eine Datei zum Wiederherstellen: ein Name im Backup-Verzeichnis oder ein Pfad.
     */
    public function pfad(string $datei): ?string
    {
        $kandidat = str_contains($datei, '/') ? $datei : $this->verzeichnis.'/'.$datei;

        return is_file($kandidat) ? $kandidat : null;
    }
}
