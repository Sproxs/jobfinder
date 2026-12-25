<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Jobsuchender;
use App\Repository\JobsuchenderRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Alert-Adressen (Glossar, Konzept § 4.3, #250): erzeugen, neu erzeugen und Mails ihrem Jobsuchenden zuordnen.
 *
 * Eine Alert-Adresse ist `<zufälliger Teil>@<ALERT_DOMAIN>`. Der zufällige Teil hat 16 Zeichen aus 32 (Kleinbuchstaben
 * und Ziffern ohne leicht verwechselbare wie l, o, 0 und 1), also 80 Bit; erraten lässt er sich nicht.
 */
final readonly class AlertAdressen
{
    /** Länge des zufälligen Teils */
    public const int LAENGE = 16;

    private const string ZEICHEN = 'abcdefghijkmnpqrstuvwxyz23456789';

    public function __construct(
        private AlertPostfachZugang $zugang,
        private JobsuchenderRepository $jobsuchende,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Ob das Postfach eingerichtet ist; sonst gibt es keine Alert-Adressen.
     */
    public function istEingerichtet(): bool
    {
        return $this->zugang->istEingerichtet();
    }

    /**
     * Die Alert-Adresse des Jobsuchenden; hat er noch keine (oder eine zu einer anderen Domain), wird sie erzeugt und
     * gespeichert.
     */
    public function adresseVon(Jobsuchender $jobsuchender): string
    {
        $adresse = $jobsuchender->getAlertAdresse();
        if (null !== $adresse && str_ends_with($adresse, '@'.$this->zugang->domain)) {
            return $adresse;
        }

        return $this->neuErzeugen($jobsuchender);
    }

    /**
     * Erzeugt eine neue Alert-Adresse und speichert sie; die alte gilt danach nicht mehr.
     */
    public function neuErzeugen(Jobsuchender $jobsuchender): string
    {
        if (!$this->istEingerichtet()) {
            throw new \LogicException('Ohne eingerichtetes Alert-Postfach gibt es keine Alert-Adressen.');
        }
        do {
            $adresse = self::zufaelligerTeil().'@'.$this->zugang->domain;
        } while (null !== $this->jobsuchende->findOneBy(['alertAdresse' => $adresse]));

        $jobsuchender->alertAdresseSetzen($adresse);
        $this->entityManager->flush();

        return $adresse;
    }

    /**
     * Der Jobsuchende, dem eine Mail an diese Empfänger gehört: der mit der ersten passenden Alert-Adresse. Null, wenn
     * keine Adresse eine Alert-Adresse ist oder ihr Konto keine Mails bekommt (unbestätigt, wartend, in der
     * Löschfrist, Konzept § 4.3); solche Mails werden gelöscht, ohne etwas zu speichern.
     *
     * @param list<string> $empfaenger Adressen aus Empfaenger::ausKopf()
     */
    public function zuordnen(array $empfaenger): ?Jobsuchender
    {
        foreach ($empfaenger as $adresse) {
            if (!str_ends_with($adresse, '@'.$this->zugang->domain)) {
                continue;
            }
            $jobsuchender = $this->jobsuchende->findOneBy(['alertAdresse' => $adresse]);
            if ($jobsuchender instanceof Jobsuchender) {
                return self::bekommtMails($jobsuchender) ? $jobsuchender : null;
            }
        }

        return null;
    }

    /**
     * Ob Mails an die Alert-Adresse des Kontos gelesen werden: nur bei bestätigten, zugelassenen Konten außerhalb der
     * Löschfrist.
     */
    public static function bekommtMails(Jobsuchender $jobsuchender): bool
    {
        return $jobsuchender->istBestaetigt() && $jobsuchender->istZugelassen() && !$jobsuchender->istInLoeschfrist();
    }

    private static function zufaelligerTeil(): string
    {
        $teil = '';
        for ($i = 0; $i < self::LAENGE; ++$i) {
            $teil .= self::ZEICHEN[random_int(0, \strlen(self::ZEICHEN) - 1)];
        }

        return $teil;
    }
}
