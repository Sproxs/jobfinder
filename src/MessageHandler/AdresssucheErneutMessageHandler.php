<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\AdresssucheErneut;
use App\Repository\BewertungRepository;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use App\Service\Bewerbungsadresse\PassenderTreffer;
use App\Service\Bewerbungsadresse\Webseitensuchen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * „Erneut suchen“ (#366, Regel 4): ruft die Originalanzeige noch einmal ab, danach beginnt die neue Suche auf der Webseite
 * der Firma (Originalanzeigenabruf::erneut()). Gibt es den Treffer nicht mehr, endet die Message ohne Abruf. Passt er
 * nicht mehr (PassenderTreffer, auch bei nicht mehr freigegebenem Konto), entfällt der Wunsch ohne Abruf, damit nicht
 * dauerhaft „wird gerade erneut gesucht“ dasteht; hat der Treffer inzwischen eine Bewerbungsadresse, ruft der Abruf
 * nichts ab und der Wunsch entfällt ebenso.
 */
#[AsMessageHandler]
final readonly class AdresssucheErneutMessageHandler
{
    public function __construct(
        private Originalanzeigenabruf $abruf,
        private Webseitensuchen $webseitensuchen,
        private BewertungRepository $bewertungen,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AdresssucheErneut $nachricht): void
    {
        $sichtung = $this->entityManager->find(Sichtung::class, $nachricht->sichtungId);
        if (null === $sichtung) {
            return;
        }
        $id = (int) $sichtung->getId();
        if (!PassenderTreffer::ist($sichtung, ($this->bewertungen->aktuelleVonSichtungen([$id])[$id] ?? null)?->getScore())) {
            $this->webseitensuchen->erneutVerwerfen($sichtung);

            return;
        }
        $this->abruf->erneut($sichtung);
        $this->entityManager->flush();
    }
}
