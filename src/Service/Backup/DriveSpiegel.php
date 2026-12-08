<?php

declare(strict_types=1);

namespace App\Service\Backup;

/**
 * Externes Ziel der Backups (Konzept § 4.9): spiegelt die wöchentlichen Dumps aus der
 * Backup-Ablage verschlüsselt nach Google Drive und holt sie von dort zurück.
 * Implementierung: RcloneDriveSpiegel (rclone mit crypt).
 *
 * Gespiegelt werden nur Dateien nach dem Muster der wöchentlichen Backups
 * (`jobfinder-<Datum>-<Uhrzeit>.dump`); andere Dateien wie Dumps vor einem Deploy nicht.
 */
interface DriveSpiegel
{
    /**
     * Mindestens ein BACKUP_DRIVE_*-Wert ist gesetzt. Ohne jeden Wert wird nicht hochgeladen.
     */
    public function istEingerichtet(): bool;

    /**
     * Lädt die Dumps hoch, die in Drive noch fehlen, und behält dort danach nur die neuesten
     * `$behalten`. Löscht nie etwas in der Backup-Ablage.
     *
     * @throws DriveSpiegelFehlgeschlagen
     */
    public function spiegeln(int $behalten): void;

    /**
     * Namen der Backups in Drive (entschlüsselt), neueste zuerst.
     *
     * @return list<string>
     *
     * @throws DriveSpiegelFehlgeschlagen
     */
    public function backups(): array;

    /**
     * Lädt ein Backup aus Drive entschlüsselt in die Backup-Ablage.
     *
     * @return string Pfad der heruntergeladenen Datei
     *
     * @throws DriveSpiegelFehlgeschlagen
     */
    public function holen(string $datei): string;
}
