<?php
declare(strict_types=1);

namespace App\Security\Infrastructure\Symfony;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The worker that makes the studio's videos: it takes them and hands them back,
 * and reaches nothing else.
 */
final readonly class StudioWorkerCaller implements UserInterface
{
    public function getUserIdentifier(): string
    {
        return 'studio-worker';
    }

    public function getRoles(): array
    {
        return ['ROLE_STUDIO_WORKER'];
    }

    public function eraseCredentials(): void
    {
    }
}
