<?php

declare(strict_types=1);

namespace App\Enums;

enum CallOriginationPartyType: string
{
    case EXTENSION = 'extension';
    case EXTERNAL = 'external';
    case OWN_DID = 'own_did';
}
