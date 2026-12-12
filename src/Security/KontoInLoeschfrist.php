<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * Anmeldung mit richtigem Passwort, aber das Konto ist in der Löschfrist (Konzept § 4.1). Die Anmeldeseite zeigt dann
 * den Hinweis auf die Mail mit dem Link „Löschung abbrechen“. Mit falschem Passwort entsteht dieser Fehler nie.
 */
final class KontoInLoeschfrist extends CustomUserMessageAccountStatusException
{
    public function __construct(\DateTimeImmutable $loeschtermin)
    {
        parent::__construct(\sprintf(
            'Für dieses Konto ist die Löschung beantragt, am %s wird es endgültig gelöscht. Bis dahin ist keine Anmeldung möglich. Willst du es behalten, öffne den Link „Löschung abbrechen“ aus der Mail zum Löschantrag.',
            $loeschtermin->format('d.m.Y'),
        ));
    }
}
