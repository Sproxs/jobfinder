<?php

declare(strict_types=1);

// Liefert PHPStan den Doctrine-EntityManager, damit phpstan-doctrine
// Entitäten, DQL und Repositories prüfen kann. Braucht keine DB-Verbindung.

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$kernel = new Kernel('dev', true);
$kernel->boot();

return $kernel->getContainer()->get('doctrine.orm.entity_manager');
