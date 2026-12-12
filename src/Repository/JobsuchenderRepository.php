<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\KontoLinkZweck;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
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
    /** So viele Tage nach der Registrierung wird ein nie bestätigtes Konto frühestens gelöscht. */
    public const int TAGE_BIS_ZUR_LOESCHUNG_UNBESTAETIGTER = 7;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Jobsuchender::class);
    }

    public function findeMitEmail(string $email): ?Jobsuchender
    {
        return $this->findOneBy(['email' => Jobsuchender::normalisiereEmail($email)]);
    }

    /**
     * Zahl der bestätigten Konten (Umfang auf der Statusseite, Konzept § 4.7).
     */
    public function anzahlBestaetigter(): int
    {
        return (int) $this->createQueryBuilder('j')
            ->select('COUNT(j.id)')
            ->where('j.bestaetigtAm IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Löscht nie bestätigte Konten, sobald 7 Tage seit der Registrierung um sind und kein Bestätigungslink mehr
     * gültig ist (Konzept § 4.1, vom PO am 11.12.2026 entschieden). Die Links des Kontos verschwinden mit
     * (Fremdschlüssel mit ON DELETE CASCADE); andere Daten hat ein unbestätigtes Konto nicht.
     *
     * @return int Zahl der gelöschten Konten
     */
    public function loescheNieBestaetigte(\DateTimeImmutable $jetzt): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            <<<'SQL'
                DELETE FROM jobsuchender j
                WHERE j.bestaetigt_am IS NULL
                  AND j.registriert_am <= :grenze
                  AND NOT EXISTS (
                      SELECT 1 FROM konto_link l
                      WHERE l.jobsuchender_id = j.id
                        AND l.zweck = :zweck
                        AND l.eingeloest_am IS NULL
                        AND l.gueltig_bis > :jetzt
                  )
                SQL,
            [
                'grenze' => $jetzt->modify(\sprintf('-%d days', self::TAGE_BIS_ZUR_LOESCHUNG_UNBESTAETIGTER)),
                'jetzt' => $jetzt,
                'zweck' => KontoLinkZweck::Bestaetigen->value,
            ],
            ['grenze' => Types::DATETIME_IMMUTABLE, 'jetzt' => Types::DATETIME_IMMUTABLE],
        );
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
