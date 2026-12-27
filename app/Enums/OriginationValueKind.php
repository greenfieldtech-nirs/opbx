<?php

declare(strict_types=1);

namespace App\Enums;

/** What a call origination `origin` or `destination` value is, decided by its value alone (ADR-0001). */
enum OriginationValueKind: string
{
    case EXTENSION = 'extension';
    case OWN_DID = 'own_did';
    case EXTERNAL = 'external';
    case INVALID = 'invalid';
}
