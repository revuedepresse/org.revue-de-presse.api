<?php
declare(strict_types=1);

namespace App\Security\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * The key one client is counted under: an IPv4 address, or the /64 an IPv6
 * address belongs to, whichever way that address is spelled.
 */
final class ClientAddressKey
{
    private const MAPPED_IPV4_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public static function of(Request $request): string
    {
        $address = @inet_pton((string) $request->getClientIp());
        if ($address === false) {
            return 'ip:unknown';
        }

        if (strlen($address) === 16 && str_starts_with($address, self::MAPPED_IPV4_PREFIX)) {
            $address = substr($address, 12);
        }

        return strlen($address) === 4
            ? 'ip4:' . inet_ntop($address)
            : 'ip6:' . bin2hex(substr($address, 0, 8));
    }
}
