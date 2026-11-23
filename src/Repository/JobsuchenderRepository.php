<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<Jobsuchender>
 */
class JobsuchenderRepository extends ServiceEntityRepository implements UserLoaderInterface, PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Jobsuchender::class);
    }

    public function findeMitEmail(string $email): ?Jobsuchender
    {
        return $this->findOneBy(['email' => Jobsuchender::normalisiereEmail($email)]);
    }

    /**
     * Login per E-Mail, unabhängig von Groß/Kleinschreibung.
     */
    public function loadUserByIdentifier(string $identifier): ?Jobsuchender
    {
        return $this->findeMitEmail($identifier);
    }

    /**
     * Ersetzt veraltete Hashes beim nächsten erfolgreichen Login.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof Jobsuchender) {
            throw new UnsupportedUserException(\sprintf('Nicht unterstützter Nutzer: %s', $user::class));
        }

        $user->setPasswort($newHashedPassword);
        $this->getEntityManager()->flush();
    }
}
