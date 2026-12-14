<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Jobsuchender;
use App\Repository\JobsuchenderRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Jede angemeldete Anfrage setzt „zuletzt aktiv“ des Jobsuchenden auf heute (Kalendertag in Europe/Berlin), mit
 * höchstens einem Schreibzugriff pro Tag und Konto (#195, Konzept § 5). Der Admin sieht den Wert in der Kontenliste.
 *
 * Läuft nach der Firewall (Priorität 8), damit der angemeldete Jobsuchende feststeht.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: -16)]
final readonly class ZuletztAktivListener
{
    public function __construct(
        private Security $security,
        private JobsuchenderRepository $jobsuchende,
        private ClockInterface $uhr,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $jobsuchender = $this->security->getUser();
        if (!$jobsuchender instanceof Jobsuchender || null === $jobsuchender->getId()) {
            return;
        }

        $this->jobsuchende->zuletztAktivVermerken($jobsuchender, $this->uhr->now());
    }
}
