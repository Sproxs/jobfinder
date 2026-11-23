<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// Test-Datenbank anlegen und auf den Stand der Migrationen bringen.
// Die Tests leeren die Tabellen selbst (siehe TestzustandZuruecksetzen).
foreach ([
    'doctrine:database:create --if-not-exists',
    'doctrine:migrations:migrate --no-interaction --allow-no-migration',
] as $befehl) {
    $ausgabe = [];
    exec(\sprintf('%s %s/bin/console %s --env=test 2>&1', \PHP_BINARY, dirname(__DIR__), $befehl), $ausgabe, $code);

    if (0 !== $code) {
        fwrite(\STDERR, implode(\PHP_EOL, $ausgabe).\PHP_EOL);
        exit($code);
    }
}
