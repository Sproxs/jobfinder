<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Über welchen API-Key ein LLM-Call lief (ADR 0008): den eigenen des Jobsuchenden oder den eines Admins über die
 * KI-Freigabe.
 */
enum LlmKeyHerkunft: string
{
    case Eigener = 'eigener';
    case Admin = 'admin';
}
