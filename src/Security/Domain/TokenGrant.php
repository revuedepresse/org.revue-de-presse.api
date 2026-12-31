<?php
declare(strict_types=1);

namespace App\Security\Domain;

/**
 * How a bearer was obtained. The member it names is not enough: a device token
 * names one too, without its holder having proved anything.
 */
enum TokenGrant: string
{
    case ApiKey = 'api_key';
    case Device = 'device';
}
