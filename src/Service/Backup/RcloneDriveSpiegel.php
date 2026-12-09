<?php

declare(strict_types=1);

namespace App\Service\Backup;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Spiegelt die wöchentlichen Dumps mit rclone in ein crypt-Remote auf Google Drive (Konzept § 4.9).
 * Inhalt und Dateinamen sind dort verschlüsselt; Passwort und Salt stehen nur in `.env.local`.
 *
 * Konfiguriert wird ausschließlich über die Umgebung (`.env.local`), eine rclone-Konfigurationsdatei
 * gibt es nicht:
 * - BACKUP_DRIVE_ORDNER: rclone-Pfad des Ordners, z. B. `gdrive:jobfinder-backups`. `gdrive:` ist das
 *   Google-Drive-Remote aus BACKUP_DRIVE_TOKEN; ein lokales Verzeichnis geht auch (Tests, CI).
 * - BACKUP_DRIVE_TOKEN: OAuth-Token von rclone (bin/wizard-drive.sh), nur für `gdrive:`
 * - BACKUP_DRIVE_CLIENT_ID, BACKUP_DRIVE_CLIENT_SECRET: der eigene OAuth-Client in Google Cloud, mit dem
 *   das Token ausgestellt wurde, nur für `gdrive:`. Ohne ihn nähme rclone seinen eingebauten, mit allen
 *   rclone-Nutzern geteilten Client (Kontingent oft erschöpft, wird 2026 abgeschaltet).
 * - BACKUP_DRIVE_PASSWORT, BACKUP_DRIVE_SALT: Passwort und Salt von rclone crypt im Klartext
 *
 * Alle Werte gehen als Umgebungsvariablen (RCLONE_CONFIG_*) an rclone, nicht als Argumente, damit sie
 * nicht in der Prozessliste stehen.
 */
#[AsAlias(DriveSpiegel::class)]
final readonly class RcloneDriveSpiegel implements DriveSpiegel
{
    public const int TIMEOUT_SEKUNDEN = 3600;

    /** Name des crypt-Remotes, das rclone aus RCLONE_CONFIG_JOBFINDERCRYPT_* bildet */
    private const string CRYPT = 'jobfindercrypt:';

    /** Fehlertexte von rclone werden auf so viele Zeichen gekürzt (das Ende zählt) */
    private const int FEHLERTEXT_ZEICHEN = 2000;

    /** Exit-Code von rclone für „Verzeichnis nicht gefunden“ */
    private const int VERZEICHNIS_FEHLT = 3;

    /** Das Google-Drive-Remote, das rclone aus RCLONE_CONFIG_GDRIVE_* bildet */
    private const string DRIVE = 'gdrive:';

    private string $ordner;
    private string $token;
    private string $clientId;
    private string $clientSecret;
    private string $passwort;
    private string $salt;

    public function __construct(
        private BackupAblage $ablage,
        #[Autowire(env: 'BACKUP_DRIVE_ORDNER')]
        string $ordner,
        #[Autowire(env: 'BACKUP_DRIVE_TOKEN')]
        string $token,
        #[Autowire(env: 'BACKUP_DRIVE_CLIENT_ID')]
        string $clientId,
        #[Autowire(env: 'BACKUP_DRIVE_CLIENT_SECRET')]
        string $clientSecret,
        #[Autowire(env: 'BACKUP_DRIVE_PASSWORT')]
        string $passwort,
        #[Autowire(env: 'BACKUP_DRIVE_SALT')]
        string $salt,
        private string $rclone = 'rclone',
    ) {
        $this->ordner = trim($ordner);
        $this->token = trim($token);
        $this->clientId = trim($clientId);
        $this->clientSecret = trim($clientSecret);
        $this->passwort = trim($passwort);
        $this->salt = trim($salt);
    }

    public function istEingerichtet(): bool
    {
        return '' !== $this->ordner.$this->token.$this->clientId.$this->clientSecret.$this->passwort.$this->salt;
    }

    public function spiegeln(int $behalten): void
    {
        $umgebung = $this->umgebung();
        $verzeichnis = $this->ablage->verzeichnisAnlegen();

        // copy statt sync: Was in Drive liegt, löscht nur das Aufräumen unten. Ein leeres oder neues
        // Backup-Verzeichnis (neuer Server) räumt Drive so nicht leer.
        $this->rclone(['copy', $verzeichnis, self::CRYPT, $this->filter()], $umgebung);

        foreach (\array_slice($this->auflisten($umgebung), $behalten) as $alt) {
            $this->rclone(['deletefile', self::CRYPT.$alt], $umgebung);
        }
    }

    public function backups(): array
    {
        return $this->auflisten($this->umgebung());
    }

    public function holen(string $datei): string
    {
        if (!BackupAblage::istBackupName($datei)) {
            throw new DriveSpiegelFehlgeschlagen(\sprintf('„%s“ ist kein Name eines Backups (jobfinder-<Datum>-<Uhrzeit>.dump).', $datei));
        }

        $umgebung = $this->umgebung();
        $ziel = $this->ablage->verzeichnisAnlegen().'/'.$datei;
        $this->rclone(['copyto', self::CRYPT.$datei, $ziel], $umgebung);

        if (!is_file($ziel)) {
            throw new DriveSpiegelFehlgeschlagen(\sprintf('Backup %s nicht in Google Drive gefunden.', $datei));
        }

        return $ziel;
    }

    /**
     * Namen der Backups im crypt-Remote, neueste zuerst.
     *
     * @param array<string, string> $umgebung
     *
     * @return list<string>
     */
    private function auflisten(array $umgebung): array
    {
        // Vor dem ersten Upload gibt es den Ordner noch nicht: keine Backups, kein Fehler
        $ausgabe = $this->rclone(['lsf', '--files-only', self::CRYPT, $this->filter()], $umgebung, ordnerDarfFehlen: true);

        $namen = array_values(array_filter(
            array_map(trim(...), explode("\n", $ausgabe)),
            BackupAblage::istBackupName(...),
        ));
        rsort($namen, \SORT_STRING);

        return $namen;
    }

    /**
     * Nur Dateien nach dem Muster der wöchentlichen Backups, nur in der obersten Ebene.
     */
    private function filter(): string
    {
        return '--include=/{{'.BackupAblage::NAMENSMUSTER.'}}';
    }

    /**
     * @return array<string, string>
     */
    private function umgebung(): array
    {
        $googleDrive = str_starts_with($this->ordner, self::DRIVE);
        $fehlend = array_keys(array_filter([
            'BACKUP_DRIVE_ORDNER' => $this->ordner,
            'BACKUP_DRIVE_PASSWORT' => $this->passwort,
            'BACKUP_DRIVE_SALT' => $this->salt,
            'BACKUP_DRIVE_TOKEN' => $googleDrive ? $this->token : 'nicht nötig',
            'BACKUP_DRIVE_CLIENT_ID' => $googleDrive ? $this->clientId : 'nicht nötig',
            'BACKUP_DRIVE_CLIENT_SECRET' => $googleDrive ? $this->clientSecret : 'nicht nötig',
        ], static fn (string $wert): bool => '' === $wert));
        if ([] !== $fehlend) {
            throw new DriveSpiegelFehlgeschlagen(\sprintf('Google Drive ist unvollständig eingerichtet, in .env.local fehlt %s.', implode(', ', $fehlend)));
        }

        $umgebung = [
            'RCLONE_CONFIG_JOBFINDERCRYPT_TYPE' => 'crypt',
            'RCLONE_CONFIG_JOBFINDERCRYPT_REMOTE' => $this->ordner,
            'RCLONE_CONFIG_JOBFINDERCRYPT_PASSWORD' => $this->verschleiern($this->passwort),
            'RCLONE_CONFIG_JOBFINDERCRYPT_PASSWORD2' => $this->verschleiern($this->salt),
            'RCLONE_CONFIG_JOBFINDERCRYPT_FILENAME_ENCRYPTION' => 'standard',
            'RCLONE_CONFIG_JOBFINDERCRYPT_DIRECTORY_NAME_ENCRYPTION' => 'true',
        ];

        if ('' !== $this->token) {
            $umgebung += [
                'RCLONE_CONFIG_GDRIVE_TYPE' => 'drive',
                // Nur Dateien, die rclone selbst angelegt hat
                'RCLONE_CONFIG_GDRIVE_SCOPE' => 'drive.file',
                'RCLONE_CONFIG_GDRIVE_TOKEN' => $this->token,
                // Der Client, für den das Token ausgestellt ist; rclone erneuert es damit
                'RCLONE_CONFIG_GDRIVE_CLIENT_ID' => $this->clientId,
                'RCLONE_CONFIG_GDRIVE_CLIENT_SECRET' => $this->clientSecret,
            ];
        }

        return $umgebung;
    }

    /**
     * rclone erwartet Passwörter in der Konfiguration „verschleiert“ (`rclone obscure`, umkehrbar,
     * kein Schutz). Der Klartext geht über stdin hinein.
     */
    private function verschleiern(string $klartext): string
    {
        return trim($this->rclone(['obscure', '-'], [], $klartext));
    }

    /**
     * @param list<string>          $argumente
     * @param array<string, string> $umgebung
     *
     * @return string Ausgabe auf stdout
     */
    private function rclone(array $argumente, array $umgebung, ?string $eingabe = null, bool $ordnerDarfFehlen = false): string
    {
        // --config "": keine Konfigurationsdatei lesen oder schreiben, alles kommt aus der Umgebung
        $prozess = new Process([$this->rclone, '--config', '', ...$argumente], null, $umgebung, $eingabe, self::TIMEOUT_SEKUNDEN);

        try {
            $prozess->run();
        } catch (ProcessException $e) {
            throw new DriveSpiegelFehlgeschlagen(\sprintf('rclone %s: %s', $argumente[0], $e->getMessage()), previous: $e);
        }

        if ($ordnerDarfFehlen && self::VERZEICHNIS_FEHLT === $prozess->getExitCode()) {
            return '';
        }

        if (!$prozess->isSuccessful()) {
            $ausgabe = trim($prozess->getErrorOutput()."\n".$prozess->getOutput());
            if ('' === $ausgabe) {
                $ausgabe = \sprintf('rclone %s endete mit Code %d', $argumente[0], $prozess->getExitCode() ?? -1);
            }

            throw new DriveSpiegelFehlgeschlagen(mb_strlen($ausgabe) > self::FEHLERTEXT_ZEICHEN ? '…'.mb_substr($ausgabe, -self::FEHLERTEXT_ZEICHEN) : $ausgabe);
        }

        return $prozess->getOutput();
    }
}
