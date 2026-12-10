<?php

declare(strict_types=1);

namespace App\Markdown;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Node\Inline\Text;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Links in fremdem Markdown (Beschreibung einer Stelle, #100): Jeder Link öffnet in einem neuen Fenster mit
 * `rel="noopener noreferrer"`, auch relative Links und `mailto:`. Bilder werden zu Links auf das Bild, damit die
 * Seite nichts von fremden Servern nachlädt.
 *
 * Registriert für den Filter `markdown_to_html` über das Tag von twig/extra-bundle.
 */
#[AutoconfigureTag('twig.markdown.league_extension')]
final class FremdeLinksExtension implements ExtensionInterface
{
    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addEventListener(DocumentParsedEvent::class, self::linksAbsichern(...));
    }

    private static function linksAbsichern(DocumentParsedEvent $event): void
    {
        $bilder = [];
        $links = [];
        foreach ($event->getDocument()->iterator() as $knoten) {
            if ($knoten instanceof Image) {
                $bilder[] = $knoten;
            } elseif ($knoten instanceof Link) {
                $links[] = $knoten;
            }
        }

        foreach ($bilder as $bild) {
            $links[] = self::alsLink($bild);
        }

        foreach ($links as $link) {
            $link->data->set('attributes/target', '_blank');
            $link->data->set('attributes/rel', 'noopener noreferrer');
        }
    }

    private static function alsLink(Image $bild): Link
    {
        $link = new Link($bild->getUrl(), null, $bild->getTitle());
        foreach ([...$bild->children()] as $kind) {
            $link->appendChild($kind);
        }
        if (null === $link->firstChild()) {
            $link->appendChild(new Text($bild->getUrl()));
        }
        $bild->replaceWith($link);

        return $link;
    }
}
