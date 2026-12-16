<?php

declare(strict_types=1);

namespace App\UserManagement\Infrastructure\Persistence;

use App\Shared\Domain\ValueObject\Uuid;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\ValueObject\Role;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager
    ) {
    }

    public function save(User $user): void
    {
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }

    public function addPhoneNumberIfMissing(Uuid $id, string $normalizedNumber): bool
    {
        return $this->entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.phoneNumber', ':phoneNumber')
            ->set('u.updatedAt', ':updatedAt')
            ->where('u.id = :id AND u.isActive = true AND u.phoneNumber IS NULL')
            ->setParameter('id', $id->value())
            ->setParameter('phoneNumber', $normalizedNumber)
            ->setParameter('updatedAt', new \DateTimeImmutable(), 'datetime_immutable')
            ->getQuery()
            ->execute() === 1;
    }

    public function findById(Uuid $id): ?User
    {
        return $this->entityManager->find(User::class, $id->value());
    }

    public function findByEmail(Email $email): ?User
    {
        return $this->entityManager->getRepository(User::class)
            ->createQueryBuilder('u')
            ->where('u.email = :email')
            ->setParameter('email', $email->value())
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByActivationToken(string $token): ?User
    {
        return $this->entityManager->getRepository(User::class)
            ->createQueryBuilder('u')
            ->where('u.activationToken = :token')
            ->setParameter('token', $token)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findAll(): array
    {
        return $this->entityManager->getRepository(User::class)->findAll();
    }

    public function findAdmins(): array
    {
        return $this->entityManager->getRepository(User::class)
            ->createQueryBuilder('u')
            ->where('u.role = :role')
            ->setParameter('role', Role::ADMIN->value)
            ->getQuery()
            ->getResult();
    }

    public function delete(User $user): void
    {
        $this->entityManager->remove($user);
        $this->entityManager->flush();
    }
}
