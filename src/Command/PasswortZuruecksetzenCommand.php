<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\JobsuchenderRepository;
use App\Security\PasswortRegeln;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Passwort-Reset ohne E-Mail-Versand (Konzept § 4.1). Fragt das neue Passwort verdeckt ab.
 */
#[AsCommand(
    name: 'jobfinder:passwort-zuruecksetzen',
    description: 'Setzt das Passwort eines Jobsuchenden neu',
)]
final readonly class PasswortZuruecksetzenCommand
{
    public function __construct(
        private JobsuchenderRepository $jobsuchenderRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private ValidatorInterface $validator,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('E-Mail-Adresse des Jobsuchenden')] string $email,
    ): int {
        $jobsuchender = $this->jobsuchenderRepository->findeMitEmail($email);

        if (null === $jobsuchender) {
            $io->error(\sprintf('Kein Jobsuchender mit der E-Mail %s gefunden.', $email));

            return Command::FAILURE;
        }

        $passwort = $this->text($io->askHidden(\sprintf('Neues Passwort (mindestens %d Zeichen)', PasswortRegeln::MINDESTLAENGE)));

        $verstoesse = $this->validator->validate($passwort, PasswortRegeln::constraints());
        if (\count($verstoesse) > 0) {
            foreach ($verstoesse as $verstoss) {
                $io->error((string) $verstoss->getMessage());
            }

            return Command::FAILURE;
        }

        if ($passwort !== $this->text($io->askHidden('Passwort wiederholen'))) {
            $io->error('Die Passwörter stimmen nicht überein.');

            return Command::FAILURE;
        }

        $jobsuchender->setPasswort($this->passwordHasher->hashPassword($jobsuchender, $passwort));
        $this->entityManager->flush();

        $io->success(\sprintf('Das Passwort für %s ist neu gesetzt.', $jobsuchender->getEmail()));

        return Command::SUCCESS;
    }

    private function text(mixed $eingabe): string
    {
        return \is_string($eingabe) ? $eingabe : '';
    }
}
