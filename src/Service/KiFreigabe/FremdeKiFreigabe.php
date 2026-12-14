<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

use App\Entity\KiFreigabe;

/**
 * Ein Admin wollte die KI-Freigabe eines anderen Admins ändern oder ausschalten (ADR 0008); nichts geändert.
 */
final class FremdeKiFreigabe extends \RuntimeException
{
    public function __construct(public readonly KiFreigabe $freigabe)
    {
        parent::__construct(\sprintf('Diese KI-Freigabe hat %s erteilt; nur dieser Admin kann sie ändern oder ausschalten.', $freigabe->getAdmin()?->getEmail() ?? 'ein anderer Admin'));
    }
}
