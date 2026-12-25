<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Jobsuchender;
use App\Entity\KontoLinkZweck;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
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
     * Zahl der bestätigten Konten außerhalb der Löschfrist (Umfang auf der Statusseite, Konzept § 4.7).
     */
    public function anzahlBestaetigter(): int
    {
        return (int) $this->createQueryBuilder('j')
            ->select('COUNT(j.id)')
            ->where('j.bestaetigtAm IS NOT NULL')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Alle zugelassenen Konten außerhalb der Löschfrist, nach E-Mail sortiert (Kontenliste des Admins, #195, #198).
     *
     * @return list<Jobsuchender>
     */
    public function zugelasseneAusserhalbDerLoeschfrist(): array
    {
        /** @var list<Jobsuchender> $konten */
        $konten = $this->createQueryBuilder('j')
            ->where('j.bestaetigtAm IS NOT NULL')
            ->andWhere('(j.zugelassenAm IS NOT NULL OR j.istAdmin = true)')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->orderBy('j.email', 'ASC')
            ->getQuery()
            ->getResult();

        return $konten;
    }

    /**
     * Konten mit eingeschalteter Tagesmail, die eine bekommen dürfen (Konzept § 4.8, #260): bestätigt, zugelassen und
     * außerhalb der Löschfrist, nach ID. Wer davon heute fällig ist, entscheidet Tagesmailtermin.
     *
     * @return list<Jobsuchender>
     */
    public function mitTagesmail(): array
    {
        /** @var list<Jobsuchender> $konten */
        $konten = $this->createQueryBuilder('j')
            ->where('j.tagesmailEingeschaltetAm IS NOT NULL')
            ->andWhere('j.bestaetigtAm IS NOT NULL')
            ->andWhere('(j.zugelassenAm IS NOT NULL OR j.istAdmin = true)')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->orderBy('j.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $konten;
    }

    /**
     * Zahl der Konten mit eingeschalteter Tagesmail für die Statusseite (#269), wie im Ticket: auch wartende,
     * unbestätigte und Konten in der Löschfrist, an die der Durchlauf (mitTagesmail()) keine Mail schickt.
     */
    public function zahlMitTagesmail(): int
    {
        return (int) $this->createQueryBuilder('j')
            ->select('COUNT(j.id)')
            ->where('j.tagesmailEingeschaltetAm IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Zahl der Konten, deren Tagesmail der Mailserver ab $beginn angenommen hat (#269), gleich ob sie noch an ist.
     */
    public function zahlTagesmailVerschicktSeit(\DateTimeImmutable $beginn): int
    {
        return (int) $this->createQueryBuilder('j')
            ->select('COUNT(j.id)')
            ->where('j.letzteTagesmailAm >= :beginn')
            ->setParameter('beginn', $beginn, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Zahl der Konten, deren Tagesmail ab $beginn endgültig gescheitert ist und danach nicht mehr rausging (#269).
     */
    public function zahlTagesmailGescheitertSeit(\DateTimeImmutable $beginn): int
    {
        return (int) $this->createQueryBuilder('j')
            ->select('COUNT(j.id)')
            ->where('j.tagesmailZuletztGescheitertAm >= :beginn')
            ->andWhere('(j.letzteTagesmailAm IS NULL OR j.letzteTagesmailAm < j.tagesmailZuletztGescheitertAm)')
            ->setParameter('beginn', $beginn, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Vermerkt einen Durchlauf der Tagesmail, der auch nach allen Wiederholungen gescheitert ist (#269), direkt in der
     * Datenbank: Das Konto muss dafür nicht geladen sein. Ein gelöschtes Konto ändert nichts.
     */
    public function tagesmailGescheitertVermerken(int $jobsuchenderId, \DateTimeImmutable $am): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE '.Jobsuchender::class.' j SET j.tagesmailZuletztGescheitertAm = :am WHERE j.id = :id',
        )
            ->setParameter('am', $am, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $jobsuchenderId)
            ->execute();
    }

    /**
     * Vermerkt eine Tagesmail, die der Mailserver angenommen hat, deren Durchlauf sich aber auch nach allen
     * Wiederholungen nicht vermerken ließ (#269), direkt in der Datenbank als letzte Mail. Nur `letzte_tagesmail_am`,
     * die Treffer gelten weiter als ungeprüft. Eine später verschickte Mail bleibt die letzte (etwa wenn die Message
     * erst Tage danach mit messenger:failed:retry erneut scheitert). Ein gelöschtes Konto ändert nichts.
     */
    public function tagesmailVerschicktVermerken(int $jobsuchenderId, \DateTimeImmutable $am): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE '.Jobsuchender::class.' j SET j.letzteTagesmailAm = :am WHERE j.id = :id AND (j.letzteTagesmailAm IS NULL OR j.letzteTagesmailAm < :am)',
        )
            ->setParameter('am', $am, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $jobsuchenderId)
            ->execute();
    }

    /**
     * Wartende Konten außerhalb der Löschfrist (bestätigt, nicht zugelassen; #198), die am längsten wartenden zuerst.
     *
     * @return list<Jobsuchender>
     */
    public function wartende(): array
    {
        /** @var list<Jobsuchender> $konten */
        $konten = $this->abfrageWartender()
            ->orderBy('j.bestaetigtAm', 'ASC')
            ->addOrderBy('j.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $konten;
    }

    /**
     * Zahl der wartenden Konten außerhalb der Löschfrist, auf Wunsch ohne ein bestimmtes Konto.
     */
    public function anzahlWartender(?Jobsuchender $ohne = null): int
    {
        $abfrage = $this->abfrageWartender()->select('COUNT(j.id)');
        if (null !== $ohne?->getId()) {
            $abfrage->andWhere('j.id <> :ohne')->setParameter('ohne', $ohne->getId());
        }

        return (int) $abfrage->getQuery()->getSingleScalarResult();
    }

    /**
     * Wartende Konten außerhalb der Löschfrist, deren E-Mail spätestens zu diesem Zeitpunkt bestätigt wurde.
     *
     * @return list<Jobsuchender>
     */
    public function wartendeBestaetigtBis(\DateTimeImmutable $grenze): array
    {
        /** @var list<Jobsuchender> $konten */
        $konten = $this->abfrageWartender()
            ->andWhere('j.bestaetigtAm <= :grenze')
            ->setParameter('grenze', $grenze, Types::DATETIME_IMMUTABLE)
            ->orderBy('j.bestaetigtAm', 'ASC')
            ->addOrderBy('j.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $konten;
    }

    /**
     * Wartende Konten außerhalb der Löschfrist, deren E-Mail spätestens zu diesem Zeitpunkt bestätigt wurde und an die
     * die Admins noch nicht erinnert wurden.
     *
     * @return list<Jobsuchender>
     */
    public function wartendeOhneErinnerungBestaetigtBis(\DateTimeImmutable $grenze): array
    {
        /** @var list<Jobsuchender> $konten */
        $konten = $this->abfrageWartender()
            ->andWhere('j.bestaetigtAm <= :grenze')
            ->andWhere('j.zulassungErinnertAm IS NULL')
            ->setParameter('grenze', $grenze, Types::DATETIME_IMMUTABLE)
            ->orderBy('j.bestaetigtAm', 'ASC')
            ->addOrderBy('j.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $konten;
    }

    private function abfrageWartender(): QueryBuilder
    {
        return $this->createQueryBuilder('j')
            ->where('j.bestaetigtAm IS NOT NULL')
            ->andWhere('j.zugelassenAm IS NULL')
            ->andWhere('j.istAdmin = false')
            ->andWhere('j.loeschungBeantragtAm IS NULL');
    }

    /**
     * Admins, die Mails zur Zulassung bekommen: bestätigt und außerhalb der Löschfrist, nach ID.
     *
     * @return list<Jobsuchender>
     */
    public function adminsAusserhalbDerLoeschfrist(): array
    {
        /** @var list<Jobsuchender> $admins */
        $admins = $this->createQueryBuilder('j')
            ->where('j.istAdmin = true')
            ->andWhere('j.bestaetigtAm IS NOT NULL')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->orderBy('j.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $admins;
    }

    /**
     * Schreibt „zuletzt aktiv“ (#195) direkt in die Datenbank, ohne flush, und nur, wenn dort noch ein anderer Tag
     * steht: Auch zwei gleichzeitige Anfragen schreiben die Zeile so höchstens einmal am Tag. Der geladene
     * Jobsuchende bekommt den Wert ebenfalls, ohne dass Doctrine ihn als Änderung sieht.
     *
     * @return bool ob die Zeile geschrieben wurde
     */
    public function zuletztAktivVermerken(Jobsuchender $jobsuchender, \DateTimeImmutable $jetzt): bool
    {
        $heute = Jobsuchender::kalendertag($jetzt);
        if ($jobsuchender->getZuletztAktiv()?->format('Y-m-d') === $heute->format('Y-m-d')) {
            return false;
        }

        $geschrieben = (int) $this->getEntityManager()->createQuery(
            'UPDATE '.Jobsuchender::class.' j SET j.zuletztAktiv = :heute WHERE j.id = :id AND (j.zuletztAktiv IS NULL OR j.zuletztAktiv <> :heute)',
        )
            ->setParameter('heute', $heute, Types::DATE_IMMUTABLE)
            ->setParameter('id', $jobsuchender->getId())
            ->execute();

        $jobsuchender->alsAktivVermerken($jetzt);
        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        if ($unitOfWork->isInIdentityMap($jobsuchender)) {
            $unitOfWork->setOriginalEntityProperty(spl_object_id($jobsuchender), 'zuletztAktiv', $jobsuchender->getZuletztAktiv());
        }

        return $geschrieben > 0;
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
     * Liest das Konto frisch aus der Datenbank und sperrt dabei die Zeilen aller Admins und die des Kontos bis zum
     * Ende der Transaktion. So entscheiden zwei Admins, die gleichzeitig ihr Konto löschen, nacheinander, wer der
     * letzte ist.
     */
    public function findeUndSperreMitAdmins(int $id): ?Jobsuchender
    {
        /** @var list<Jobsuchender> $konten */
        $konten = $this->createQueryBuilder('j')
            ->where('j.id = :id OR j.istAdmin = true')
            ->setParameter('id', $id)
            ->orderBy('j.id')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();

        foreach ($konten as $konto) {
            if ($konto->getId() === $id) {
                return $konto;
            }
        }

        return null;
    }

    /**
     * Ob es außer diesem Konto einen Admin gibt, der bleibt: bestätigt und nicht in der Löschfrist.
     */
    public function gibtEsAnderenAdmin(Jobsuchender $jobsuchender): bool
    {
        return (int) $this->createQueryBuilder('j')
            ->select('COUNT(j.id)')
            ->where('j.istAdmin = true')
            ->andWhere('j.bestaetigtAm IS NOT NULL')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->andWhere('j.id <> :id')
            ->setParameter('id', $jobsuchender->getId())
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * IDs der Konten, deren Löschung spätestens zu diesem Zeitpunkt beantragt wurde (fällig für die endgültige
     * Löschung).
     *
     * @return list<int>
     */
    public function idsBeantragtBis(\DateTimeImmutable $grenze): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('j')
            ->select('j.id')
            ->where('j.loeschungBeantragtAm IS NOT NULL')
            ->andWhere('j.loeschungBeantragtAm <= :grenze')
            ->setParameter('grenze', $grenze, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Löscht die Konten endgültig, deren Löschung spätestens zu diesem Zeitpunkt beantragt wurde (Konzept § 4.1).
     * Mit dem Konto verschwindet über die Fremdschlüssel (ON DELETE CASCADE) alles, was nur ihm gehört:
     * Kandidatenprofil, Suchprofile, Sichtungen mit Verlauf und Bewertungen, LLM-Verbrauch, Links und seine
     * manuellen Anzeigen samt deren Orten und seine KI-Freigabe; der API-Key steht am Konto selbst. KI-Freigaben, die
     * er als Admin erteilt hat, und Verbrauch über seinen Key verlieren nur den Verweis auf ihn (ON DELETE SET NULL).
     * Stellen und die Anzeigen anderer Quellen bleiben.
     *
     * @return list<int> IDs der gelöschten Konten
     */
    public function loescheBeantragtBis(\DateTimeImmutable $grenze): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'DELETE FROM jobsuchender WHERE loeschung_beantragt_am IS NOT NULL AND loeschung_beantragt_am <= :grenze RETURNING id',
            ['grenze' => $grenze],
            ['grenze' => Types::DATETIME_IMMUTABLE],
        );

        return array_map(static function (mixed $id): int {
            \assert(\is_int($id) || \is_string($id));

            return (int) $id;
        }, $ids);
    }

    /**
     * Sperrt die Zeilen der angegebenen Konten, die noch warten und nicht in der Löschfrist sind (#198), bis zum Ende
     * der Transaktion und liefert ihre IDs; zugelassene Konten und Admins sind nicht dabei.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function wartendeSperren(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $gesperrt = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM jobsuchender WHERE id IN (:ids) AND bestaetigt_am IS NOT NULL AND zugelassen_am IS NULL AND ist_admin = false AND loeschung_beantragt_am IS NULL ORDER BY id FOR UPDATE',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return array_map(static function (mixed $id): int {
            \assert(\is_int($id) || \is_string($id));

            return (int) $id;
        }, $gesperrt);
    }

    /**
     * Löscht wartende Konten endgültig (abgelehnt oder nach Ablauf der Zulassungsfrist, #198), aber nur, wenn sie
     * noch warten und nicht in der Löschfrist sind. Mit dem Konto verschwindet über die Fremdschlüssel alles, was nur
     * ihm gehört, wie bei loescheBeantragtBis().
     *
     * @param list<int> $ids
     *
     * @return list<int> IDs der gelöschten Konten
     */
    public function loescheWartende(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $geloescht = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'DELETE FROM jobsuchender WHERE id IN (:ids) AND bestaetigt_am IS NOT NULL AND zugelassen_am IS NULL AND ist_admin = false AND loeschung_beantragt_am IS NULL RETURNING id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return array_map(static function (mixed $id): int {
            \assert(\is_int($id) || \is_string($id));

            return (int) $id;
        }, $geloescht);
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
