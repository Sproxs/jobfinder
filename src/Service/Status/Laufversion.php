<?php

declare(strict_types=1);

namespace App\Service\Status;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Welcher Stand läuft (Konzept § 4.10): der Image-Tag aus `compose.prod.yaml`
 * (`JOBFINDER_IMAGE_TAG`, setzt das Deploy-Skript) und der Commit, aus dem das
 * Produktions-Image gebaut wurde (`JOBFINDER_COMMIT`, beim Bauen ins Image geschrieben).
 * Im Dev-Setup ist beides leer.
 */
final readonly class Laufversion
{
    private const string COMMIT_URL = 'https://github.com/Sproxs/jobfinder/commit/';

    public ?string $imageTag;

    /** Vollständiger SHA des Commits, nur Hex-Zeichen */
    public ?string $commit;

    public function __construct(
        #[Autowire(env: 'default::JOBFINDER_IMAGE_TAG')]
        ?string $imageTag,
        #[Autowire(env: 'default::JOBFINDER_COMMIT')]
        ?string $commit,
    ) {
        $imageTag = trim($imageTag ?? '');
        $commit = strtolower(trim($commit ?? ''));

        $this->imageTag = '' === $imageTag ? null : $imageTag;
        $this->commit = 1 === preg_match('/^[0-9a-f]{7,40}$/', $commit) ? $commit : null;
    }

    public function istBekannt(): bool
    {
        return null !== $this->imageTag || null !== $this->commit;
    }

    public function kurzerCommit(): ?string
    {
        return null === $this->commit ? null : substr($this->commit, 0, 7);
    }

    public function commitUrl(): ?string
    {
        return null === $this->commit ? null : self::COMMIT_URL.$this->commit;
    }
}
