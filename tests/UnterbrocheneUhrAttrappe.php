<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

/**
 * Uhr, deren Schlaf wie bei einem eintreffenden Signal vorzeitig endet: Jedes sleep() rückt
 * höchstens um $hoechstensSekunden vor. So bricht ein Signal sleep()/usleep() in PHP ab, etwa
 * wenn `docker/consume.sh` dem Consumer beim Stoppen alle 0,5 s erneut SIGTERM schickt (#131).
 */
final class UnterbrocheneUhrAttrappe implements ClockInterface
{
    /** @var list<float> */
    public array $schlafzeiten = [];

    private MockClock $uhr;

    public function __construct(string $jetzt, private readonly float $hoechstensSekunden)
    {
        $this->uhr = new MockClock($jetzt);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->uhr->now();
    }

    public function sleep(float|int $seconds): void
    {
        $this->schlafzeiten[] = (float) $seconds;
        $this->uhr->sleep(min((float) $seconds, $this->hoechstensSekunden));
    }

    public function withTimeZone(\DateTimeZone|string $timezone): static
    {
        $kopie = clone $this;
        $kopie->uhr = $this->uhr->withTimeZone($timezone);

        return $kopie;
    }
}
