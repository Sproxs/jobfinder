<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Arbeitsmodell;
use App\Service\Design\Darstellung;
use App\Service\Design\NeuesDesign;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig-Funktionen für den Schalter „Neues Design ansehen“ und den Rahmen des neuen Designs (#346).
 */
final readonly class NeuesDesignExtension
{
    public function __construct(
        private NeuesDesign $neuesDesign,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * `{{ neues_design_eingeschaltet() }}`: ob auf diesem Gerät der Schalter an ist (für die Einstellungen).
     */
    #[AsTwigFunction('neues_design_eingeschaltet')]
    public function eingeschaltet(): bool
    {
        $request = $this->requestStack->getMainRequest();

        return null !== $request && $this->neuesDesign->istEingeschaltet($request);
    }

    /**
     * `{{ darstellung() }}`: hell, dunkel oder wie das Gerät, gewählt im Kontomenü.
     */
    #[AsTwigFunction('darstellung')]
    public function darstellung(): Darstellung
    {
        $request = $this->requestStack->getMainRequest();

        return null === $request ? Darstellung::Geraet : Darstellung::aus($request);
    }

    /**
     * `{{ darstellungen() }}`: alle Wahlmöglichkeiten für das Kontomenü.
     *
     * @return list<Darstellung>
     */
    #[AsTwigFunction('darstellungen')]
    public function darstellungen(): array
    {
        return Darstellung::cases();
    }

    /**
     * `{{ email|initialen }}`: bis zu zwei Buchstaben für den Konto-Knopf, aus dem Teil vor dem @, getrennt an Punkt,
     * Bindestrich, Unterstrich oder Plus („erika.beispiel@…“ ergibt „EB“, „erika@…“ ergibt „E“).
     */
    #[AsTwigFilter('initialen')]
    public function initialen(string $email): string
    {
        $lokal = explode('@', $email, 2)[0];
        $teile = preg_split('/[._+\-]+/u', $lokal, -1, \PREG_SPLIT_NO_EMPTY);
        $buchstaben = '';
        foreach (false === $teile ? [] : \array_slice($teile, 0, 2) as $teil) {
            if (1 === preg_match('/\p{L}/u', $teil, $treffer)) {
                $buchstaben .= mb_strtoupper($treffer[0]);
            }
        }

        return '' === $buchstaben ? '?' : $buchstaben;
    }

    /**
     * `{{ passungszeichen_form(arbeitsmodell) }}`: Form der Stelle im Passungszeichen (regeln.md § 1): rund ist Remote,
     * Bogen ist Hybrid, eckig ist Vor Ort. „Homeoffice möglich“ zeigt den Bogen (teils zu Hause), ein unbekanntes
     * Arbeitsmodell das Quadrat; das Arbeitsmodell steht ohnehin als Text daneben.
     */
    #[AsTwigFunction('passungszeichen_form')]
    public function passungszeichenForm(?Arbeitsmodell $arbeitsmodell): string
    {
        return match ($arbeitsmodell) {
            Arbeitsmodell::Remote => 'rund',
            Arbeitsmodell::Hybrid, Arbeitsmodell::HomeofficeMoeglich => 'bogen',
            Arbeitsmodell::VorOrt, Arbeitsmodell::Unbekannt, null => 'eckig',
        };
    }
}
