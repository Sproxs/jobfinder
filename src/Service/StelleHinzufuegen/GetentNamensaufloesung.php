<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Namensauflösung in einem eigenen Prozess (`getent ahosts`, also der Resolver des Systems samt /etc/hosts). Läuft
 * das Zeitlimit ab, wird der Prozess beendet; so kann ein Nameserver, der nicht antwortet, den Abruf nicht länger
 * aufhalten als erlaubt.
 */
#[AsAlias(Namensaufloesung::class)]
final readonly class GetentNamensaufloesung implements Namensaufloesung
{
    /** getent endet mit 2, wenn es den Namen nicht gibt */
    private const int NICHT_GEFUNDEN = 2;

    /**
     * @param list<string> $befehl Befehl, an den der Host als letztes Argument angehängt wird (in Tests ersetzbar)
     */
    public function __construct(
        private LoggerInterface $logger,
        #[Autowire(['getent', 'ahosts', '--'])]
        private array $befehl = ['getent', 'ahosts', '--'],
    ) {
    }

    public function aufloesen(string $host, float $sekunden): ?string
    {
        if ($sekunden <= 0.0) {
            throw new NamensaufloesungZeitUeberschritten($host);
        }

        $prozess = new Process([...$this->befehl, $host]);
        $prozess->setTimeout($sekunden);
        try {
            $prozess->run();
        } catch (ProcessTimedOutException $e) {
            throw new NamensaufloesungZeitUeberschritten($host, $e);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Namensauflösung für „Stelle per URL“ ließ sich nicht starten: {fehler}', ['fehler' => $e->getMessage()]);

            return null;
        }

        if (!$prozess->isSuccessful()) {
            if (self::NICHT_GEFUNDEN !== $prozess->getExitCode()) {
                $this->logger->warning('Namensauflösung für „Stelle per URL“ endet mit {code}: {fehler}', ['code' => $prozess->getExitCode(), 'fehler' => trim($prozess->getErrorOutput())]);
            }

            return null;
        }

        return self::ersteAdresse($prozess->getOutput());
    }

    /**
     * Jede Zeile von `getent ahosts` beginnt mit einer Adresse. IPv4 geht vor, wie bei Symfonys eigener Auflösung.
     */
    private static function ersteAdresse(string $ausgabe): ?string
    {
        $ipv6 = null;
        foreach (preg_split('/\R/', $ausgabe, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $zeile) {
            $adresse = strtok(trim($zeile), " \t");
            if (false === $adresse) {
                continue;
            }
            if (false !== filter_var($adresse, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
                return $adresse;
            }
            if (null === $ipv6 && false !== filter_var($adresse, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                $ipv6 = $adresse;
            }
        }

        return $ipv6;
    }
}
