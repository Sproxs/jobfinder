<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Einstellung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Einstellung>
 */
class EinstellungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Einstellung::class);
    }

    public function wert(string $schluessel): ?string
    {
        return $this->find($schluessel)?->getWert();
    }

    /**
     * Legt die Einstellung an oder ändert sie. Speichert erst mit dem nächsten flush().
     */
    public function setzen(string $schluessel, string $wert): void
    {
        $einstellung = $this->find($schluessel);

        if (null === $einstellung) {
            $this->getEntityManager()->persist(new Einstellung($schluessel, $wert));

            return;
        }

        $einstellung->setWert($wert);
    }
}
