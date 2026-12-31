<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Repository;

use App\Newsletter\Domain\Entity\Subscriber;
use App\Newsletter\Domain\Repository\SubscriberAlreadyEnrolled;
use App\Newsletter\Domain\Repository\SubscriberRepository;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\OpaqueToken;
use App\Newsletter\Domain\ValueObject\SubscriberStatus;
use App\Newsletter\Infrastructure\Crypto\AddressHashKey;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UlidType;

final class DoctrineSubscriberRepository implements SubscriberRepository
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ManagerRegistry $doctrine,
        private readonly AddressHashKey $hashKey,
    ) {}

    public function save(Subscriber $subscriber): void
    {
        $this->em->getClassMetadata(Subscriber::class)
            ->setFieldValue($subscriber, 'emailHash', $this->hashKey->seal($subscriber->emailHash()));
        $this->em->persist($subscriber);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $e) {
            // A failed flush closes the entity manager for good.
            $this->doctrine->resetManager();

            throw new SubscriberAlreadyEnrolled('this address is already enrolled in this edition', 0, $e);
        }
    }

    public function findByEmailHash(string $emailHash, Edition $edition = Edition::FrenchMedia): ?Subscriber
    {
        return $this->em->getRepository(Subscriber::class)
            ->findOneBy(['emailHash' => $this->hashKey->storedForms($emailHash), 'edition' => $edition]);
    }

    public function findByConfirmToken(OpaqueToken $token): ?Subscriber
    {
        return $this->em->getRepository(Subscriber::class)
            ->findOneBy(['confirmToken' => $token->value()]);
    }

    public function findByUnsubToken(OpaqueToken $token): ?Subscriber
    {
        return $this->em->getRepository(Subscriber::class)
            ->findOneBy(['unsubToken' => $token->value()]);
    }

    public function iterateActive(int $batchSize = 200, ?Edition $edition = null): iterable
    {
        return $this->iterateByStatus(SubscriberStatus::Active->value, $batchSize, $edition);
    }

    public function truncate(): int
    {
        $conn = $this->em->getConnection();
        $count = (int) $conn->executeQuery('SELECT COUNT(*) FROM newsletter_subscribers')->fetchOne();
        $sql = $conn->getDatabasePlatform()->getTruncateTableSQL('newsletter_subscribers');
        $conn->executeStatement($sql);
        $this->em->clear();
        return $count;
    }

    public function iterateByStatus(string $status, int $batchSize = 200, ?Edition $edition = null): iterable
    {
        $qb = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Subscriber::class, 's')
            ->where('s.status = :status')
            ->orderBy('s.id', 'ASC')
            ->setParameter('status', $status);
        if ($edition !== null) {
            $qb->andWhere('s.edition = :edition')->setParameter('edition', $edition->value);
        }

        do {
            $rows = $qb->setMaxResults($batchSize)->getQuery()->getResult();
            foreach ($rows as $row) {
                yield $row;
            }
            if ($rows !== []) {
                $qb->andWhere('s.id > :last')->setParameter('last', end($rows)->id(), UlidType::NAME);
            }
            $this->em->clear();
        } while (count($rows) === $batchSize);
    }
}
