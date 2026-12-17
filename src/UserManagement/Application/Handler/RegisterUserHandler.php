<?php

declare(strict_types=1);

namespace App\UserManagement\Application\Handler;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Shared\Domain\ValueObject\Uuid;
use App\UserManagement\Application\Command\RegisterUserCommand;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Email;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RegisterUserHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private bool $requireEmailActivation = true,
        private ?WorkflowPeopleEvents $workflowEvents = null,
        private ?EventDispatcherInterface $events = null,
    ) {
    }

    public function __invoke(RegisterUserCommand $command): void
    {
        $this->userRepository->save($this->create($command));
    }

    /** Save the account and its group workflow entry together; dispatch the activation email after commit. */
    public function registerWithProvisioning(RegisterUserCommand $command, callable $provision): void
    {
        if ($this->workflowEvents === null || $this->events === null) {
            $this($command);
            $provision();
            return;
        }

        $user = $this->create($command);
        $domainEvents = $user->pullDomainEvents();
        WorkflowPeopleEvents::during($this->workflowEvents, function () use ($user, $provision): void {
            $this->userRepository->save($user);
            $provision();
        });
        foreach ($domainEvents as $event) {
            $this->events->dispatch($event);
        }
    }

    private function create(RegisterUserCommand $command): User
    {
        // Check if user with this email already exists
        $existingUser = $this->userRepository->findByEmail(Email::fromString($command->email));
        if ($existingUser !== null) {
            throw new \DomainException('User with this email already exists');
        }

        $user = User::register(
            Uuid::fromString($command->id),
            $command->name,
            Email::fromString($command->email),
            password_hash($command->password, PASSWORD_BCRYPT),
            $command->phoneNumber
        );

        if (!$this->requireEmailActivation) {
            $user->activate($user->activationToken());
        }

        return $user;
    }
}
