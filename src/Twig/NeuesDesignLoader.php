<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Design\NeuesDesign;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Vorlagen des neuen Designs (#346): Ist das neue Design für die Anfrage aktiv ({@see NeuesDesign}), lädt Twig statt
 * `pfad/name.html.twig` die Vorlage `neu/pfad/name.html.twig`, sofern es sie gibt. Weil auch `base.html.twig` so
 * aufgelöst wird, erscheint eine alte Seite ohne neue Vorlage im neuen Rahmen (`neu/base.html.twig`). Controller
 * bleiben dieselben.
 *
 * Der Cache-Schlüssel ist der der aufgelösten Datei; beide Fassungen einer Vorlage liegen so getrennt im Cache.
 */
#[AsDecorator('twig.loader.native_filesystem')]
final readonly class NeuesDesignLoader implements LoaderInterface
{
    public const string ORDNER = 'neu/';

    public function __construct(
        #[AutowireDecorated]
        private LoaderInterface $inner,
        private NeuesDesign $neuesDesign,
    ) {
    }

    public function getSourceContext(string $name): Source
    {
        return $this->inner->getSourceContext($this->aufloesen($name));
    }

    public function getCacheKey(string $name): string
    {
        return $this->inner->getCacheKey($this->aufloesen($name));
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->inner->isFresh($this->aufloesen($name), $time);
    }

    public function exists(string $name): bool
    {
        return $this->inner->exists($name);
    }

    private function aufloesen(string $name): string
    {
        if (str_starts_with($name, self::ORDNER) || str_starts_with($name, '@') || !$this->neuesDesign->istAktiv()) {
            return $name;
        }

        $neu = self::ORDNER.$name;

        return $this->inner->exists($neu) ? $neu : $name;
    }
}
