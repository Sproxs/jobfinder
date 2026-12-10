<?php

declare(strict_types=1);

namespace App\Service\Llm;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Liest Prompts aus `prompts/<name>.md`. Eine Datei beginnt mit einem YAML-Kopf zwischen zwei Zeilen `---`,
 * der `prompt_version` (ganze Zahl ab 1) nennt; danach folgt der Text des Prompts.
 */
final readonly class Prompts
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/prompts')]
        private string $verzeichnis,
    ) {
    }

    /**
     * @throws \RuntimeException wenn die Datei fehlt oder Kopf, Version oder Text nicht stimmen
     */
    public function laden(string $name): Prompt
    {
        if (1 !== preg_match('/^[a-z0-9-]+$/', $name)) {
            throw new \RuntimeException(\sprintf('Ungültiger Prompt-Name „%s“.', $name));
        }
        $datei = $this->verzeichnis.'/'.$name.'.md';
        $inhalt = is_file($datei) ? file_get_contents($datei) : false;
        if (false === $inhalt) {
            throw new \RuntimeException(\sprintf('Prompt „%s“ fehlt (%s).', $name, $datei));
        }

        if (1 !== preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', $inhalt, $teile)) {
            throw new \RuntimeException(\sprintf('Prompt „%s“ hat keinen Kopf mit prompt_version.', $name));
        }
        try {
            $kopf = Yaml::parse($teile[1]);
        } catch (ParseException $e) {
            throw new \RuntimeException(\sprintf('Kopf von Prompt „%s“ ist kein YAML: %s', $name, $e->getMessage()));
        }
        $version = \is_array($kopf) ? ($kopf['prompt_version'] ?? null) : null;
        if (!\is_int($version) || $version < 1) {
            throw new \RuntimeException(\sprintf('Prompt „%s“ braucht eine prompt_version ab 1.', $name));
        }
        $text = trim($teile[2]);
        if ('' === $text) {
            throw new \RuntimeException(\sprintf('Prompt „%s“ ist leer.', $name));
        }

        return new Prompt($name, $version, $text);
    }
}
