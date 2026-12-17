<?php

declare(strict_types=1);

namespace App\PointsManagement\Infrastructure\Persistence;

use App\PointsManagement\Domain\Entity\Account;
use App\PointsManagement\Domain\Repository\AccountRepositoryInterface;
use App\PointsManagement\Domain\ValueObject\AccountKind;
use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class DoctrineAccountRepository implements AccountRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function find(Uuid $userId, AccountKind $kind): ?Account
    {
        return $this->entityManager->getRepository(Account::class)->createQueryBuilder('a')
            ->where('a.userId = :user')->andWhere('a.kind = :kind')
            ->setParameter('user', $userId)->setParameter('kind', $kind->value)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getOneOrNullResult();
    }

    public function ofUser(Uuid $userId): array
    {
        return $this->entityManager->getRepository(Account::class)->createQueryBuilder('a')
            ->where('a.userId = :user')->setParameter('user', $userId)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    public function save(Account $account): void
    {
        $this->entityManager->persist($account);
        $this->entityManager->flush();
    }
}
