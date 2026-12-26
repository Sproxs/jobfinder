<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

/**
 * Der Link einer Anzeige in der Oberfläche (Konzept § 4.3, #252): der gespeicherte Link, sonst der verschlüsselte
 * Originallink einer Anzeige aus einer Mail, entschlüsselt nur für ihren Jobsuchenden. Für alle anderen, auch einen
 * Admin, hat sie dann keinen Link.
 */
final readonly class AnzeigenLink
{
    public function __construct(
        private Security $security,
        private ApiKeyVerschluesselung $verschluesselung,
    ) {
    }

    /**
     * `{{ anzeige_link(anzeige) }}`: der Link oder null.
     */
    #[AsTwigFunction('anzeige_link')]
    public function link(Anzeige $anzeige): ?string
    {
        if (null !== $anzeige->getUrl()) {
            return $anzeige->getUrl();
        }
        $verschluesselt = $anzeige->getOriginalLink();
        $nutzer = $this->security->getUser();
        if (null === $verschluesselt || !$nutzer instanceof Jobsuchender || !$anzeige->gehoert($nutzer)) {
            return null;
        }

        try {
            $link = $this->verschluesselung->entschluesseln($verschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }

        // Nur ein https-Link wird zum Link; gespeichert werden ohnehin nur solche (StepstoneMail, IndeedMail)
        return str_starts_with($link, 'https://') ? $link : null;
    }
}
