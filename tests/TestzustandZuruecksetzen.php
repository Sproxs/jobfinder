<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Before;

/**
 * Leert vor jedem Test alle Tabellen der Entitäten, die Messenger-Transporte (Tabelle
 * `messenger_messages`) und die Zähler der Login-Drosselung,
 * damit Tests unabhängig voneinander laufen, auch bei mehreren Läufen pro Minute.
 *
 * Für KernelTestCase und WebTestCase. Fährt den Kernel am Ende wieder herunter, damit
 * createClient() danach weiter funktioniert.
 */
trait TestzustandZuruecksetzen
{
    #[Before]
    protected function testzustandZuruecksetzen(): void
    {
        $container = self::getContainer();
        $container->get('cache.rate_limiter')->clear();

        $entityManager = $container->get(EntityManagerInterface::class);

        $tabellen = ['messenger_messages'];
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadaten) {
            $tabellen[] = $metadaten->getTableName();
        }

        $entityManager->getConnection()->executeStatement(
            \sprintf('TRUNCATE %s RESTART IDENTITY CASCADE', implode(', ', $tabellen)),
        );

        $entityManager->clear();
        self::ensureKernelShutdown();
    }
}
