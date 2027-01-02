<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\AdresssucheErneut;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * „Erneut suchen“ (#366, Regel 4): ruft die Originalanzeige noch einmal ab, danach beginnt die neue Suche auf der Webseite
 * der Firma (Originalanzeigenabruf::erneut()). Gibt es den Treffer nicht mehr oder ist das Konto nicht mehr freigegeben,
 * endet die Message ohne Abruf; hat der Treffer inzwischen eine Bewerbungsadresse, ruft der Abruf nichts ab.
 */
#[AsMessageHandler]
final readonly class AdresssucheErneutMessageHandler
{
    public function __construct(
        private Originalanzeigenabruf $abruf,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AdresssucheErneut $nachricht): void
    {
        $sichtung = $this->entityManager->find(Sichtung::class, $nachricht->sichtungId);
        if (null === $sichtung || !$sichtung->getJobsuchender()->istAutomatischBewerbenFreigegeben()) {
            return;
        }
        $this->abruf->erneut($sichtung);
        $this->entityManager->flush();
    }
}
