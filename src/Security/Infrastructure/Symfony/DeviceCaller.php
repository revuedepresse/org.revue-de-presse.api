<?php
declare(strict_types=1);

namespace App\Security\Infrastructure\Symfony;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * An installed app that presented no secret: it reads, and never writes.
 */
final readonly class DeviceCaller implements UserInterface
{
    public function getUserIdentifier(): string
    {
        return 'device';
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
    }
}
