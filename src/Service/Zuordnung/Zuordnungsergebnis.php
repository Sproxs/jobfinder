<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Stelle;

final readonly class Zuordnungsergebnis
{
    /**
     * @param bool $stelleGeaendert ob die Zuordnung die Stelle angelegt oder geändert hat (neue Stelle, Anzeige
     *                              zugeordnet, Ort oder Angabe ergänzt, wieder ausgeschrieben); dann wird sie
     *                              gesichtet (Konzept § 3, „Sichten nach dem Zuordnen“)
     */
    public function __construct(
        public Anzeige $anzeige,
        public ZuordnungsArt $art,
        public bool $stelleGeaendert,
    ) {
    }

    public function istNeueAnzeige(): bool
    {
        return ZuordnungsArt::AnzeigeAktualisiert !== $this->art;
    }

    public function stelle(): Stelle
    {
        return $this->anzeige->getStelle();
    }
}
