<?php
declare(strict_types=1);

namespace App\Security\Infrastructure\Symfony;

use App\Membership\Domain\Entity\Member;
use App\Security\Domain\AccessTokenStore;
use App\Security\Domain\TokenGrant;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final class ApiAccessTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private readonly AccessTokenStore $store,
        private readonly EntityRepository $memberRepository,
        #[\SensitiveParameter] private readonly string $studioWorkerKey = '',
    ) {
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        if ($this->studioWorkerKey !== '' && hash_equals($this->studioWorkerKey, $accessToken)) {
            return new UserBadge('studio-worker', static fn (): UserInterface => new StudioWorkerCaller());
        }

        $record = $this->store->resolve($accessToken);
        if ($record === null) {
            throw new BadCredentialsException('Invalid or expired access token.');
        }

        return new UserBadge(
            $record->memberId,
            fn(string $id): ?UserInterface => $this->callerFor($id, $record->grant),
        );
    }

    private function callerFor(string $memberId, TokenGrant $grant): ?UserInterface
    {
        /** @var Member|null $member */
        $member = $this->memberRepository->find((int) $memberId);
        if ($member === null || !$member->isEnabled()) {
            return null;
        }

        return match ($grant) {
            TokenGrant::ApiKey => $member,
            TokenGrant::Device => new DeviceCaller(),
        };
    }
}
