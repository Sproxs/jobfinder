<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Kandidatenprofil;
use App\Service\Kandidatenprofil\KandidatenprofilNichtEntschluesselbar;
use App\Service\Kandidatenprofil\KandidatenprofilVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;

/**
 * Hält Lebenslauf, Prioritäten und Musteranschreiben in der Datenbank verschlüsselt (#152): entschlüsselt nach dem Laden und
 * verschlüsselt vor dem Schreiben, wenn sich der Klartext geändert hat. Ein unverändertes Kandidatenprofil wird
 * nicht neu verschlüsselt (sonst schriebe jede neue Nonce die Zeile neu).
 *
 * Lässt sich ein Wert nicht entschlüsseln, gilt das ganze Kandidatenprofil als nicht entschlüsselbar: Lebenslauf
 * und Prioritäten sind leer, die gespeicherten Werte bleiben, wie sie sind.
 */
#[AsEntityListener(event: Events::postLoad, method: 'entschluesseln', entity: Kandidatenprofil::class)]
#[AsEntityListener(event: Events::preFlush, method: 'verschluesseln', entity: Kandidatenprofil::class)]
final readonly class KandidatenprofilVerschluesselungListener
{
    public function __construct(
        private KandidatenprofilVerschluesselung $verschluesselung,
        private LoggerInterface $logger,
    ) {
    }

    public function entschluesseln(Kandidatenprofil $profil): void
    {
        $gespeichert = $profil->gespeicherteWerte();

        try {
            $profil->entschluesseltSetzen(
                $this->verschluesselung->entschluesseln($gespeichert['lebenslauf']),
                $this->verschluesselung->entschluesseln($gespeichert['prioritaeten']),
                $this->verschluesselung->entschluesseln($gespeichert['musteranschreiben']),
            );
        } catch (KandidatenprofilNichtEntschluesselbar $e) {
            $profil->alsNichtEntschluesselbarMarkieren();
            $this->logger->warning('Kandidatenprofil {kandidatenprofil} lässt sich nicht entschlüsseln: {grund}', [
                'kandidatenprofil' => $profil->getId(),
                'grund' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Verschlüsselt ein neues, geändertes oder zum Verschlüsseln vorgemerktes Kandidatenprofil. Ein nur geladenes
     * bleibt unberührt, auch Altbestand im Klartext: Sonst schriebe z. B. der Worker beim Bewerten einen älteren
     * Stand über eine gleichzeitige Änderung des Jobsuchenden.
     *
     * @throws ServerSchluesselFehlt wenn ein neues oder geändertes Kandidatenprofil ohne gültigen LLM_KEY_SCHLUESSEL
     *                               gespeichert werden soll
     */
    public function verschluesseln(Kandidatenprofil $profil): void
    {
        if (!$profil->istEntschluesselbar() || !$profil->istZuVerschluesseln()) {
            return;
        }

        $profil->verschluesseltSetzen(
            $this->verschluesselung->verschluesseln($profil->getLebenslauf()),
            $this->verschluesselung->verschluesseln($profil->getPrioritaeten()),
            $this->verschluesselung->verschluesseln($profil->getMusteranschreiben()),
        );
    }
}
