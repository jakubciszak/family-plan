<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Presentation\Api\Dto\Team\CreateTeamRequest;
use App\Presentation\Api\Dto\Team\InviteToTeamRequest;
use App\Presentation\Api\Dto\Team\UpdateTeamRequest;
use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Application\Command\AcceptInvitationCommand;
use App\TeamManagement\Application\Command\CreateTeamCommand;
use App\TeamManagement\Application\Command\InviteToTeamCommand;
use App\TeamManagement\Application\Command\RemoveMemberCommand;
use App\TeamManagement\Application\Command\UpdateTeamCommand;
use App\TeamManagement\Application\Query\GetTeamInvitationsQuery;
use App\TeamManagement\Application\Query\GetTeamMembersQuery;
use App\TeamManagement\Application\Query\GetUserInvitationsQuery;
use App\TeamManagement\Application\Query\GetUserTeamsQuery;
use App\TeamManagement\Application\Service\InvitationLinkGenerator;
use App\TeamManagement\Domain\Entity\Team;
use App\TeamManagement\Domain\Entity\TeamInvitation;
use App\TeamManagement\Domain\ReadModel\TeamMembership;
use App\TeamManagement\Domain\Repository\TeamInvitationRepositoryInterface;
use App\TeamManagement\Domain\Repository\TeamRepositoryInterface;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserSettings\Application\Service\Personalisations;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/teams', name: 'api_team_')]
#[OA\Tag(name: 'Teams')]
class TeamApiController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly MessageBusInterface $queryBus,
        private readonly UserRepositoryInterface $userRepository,
        private readonly TeamMembershipRepositoryInterface $memberships,
        private readonly InvitationLinkGenerator $invitationLink,
        private readonly TeamInvitationRepositoryInterface $invitationRepository,
        private readonly TeamRepositoryInterface $teamRepository,
        private readonly Personalisations $personalisations,
        private readonly GuardianSmsPolicy $guardianSms
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Get(
        path: '/api/teams',
        summary: 'List user teams',
        tags: ['Teams']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of teams the current user is a member of',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'teams',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                            new OA\Property(property: 'name', type: 'string'),
                            new OA\Property(property: 'description', type: 'string', nullable: true),
                            new OA\Property(property: 'createdBy', type: 'string', format: 'uuid'),
                            new OA\Property(property: 'createdAt', type: 'string', format: 'date-time')
                        ]
                    )
                )
            ]
        )
    )]
    public function list(): JsonResponse
    {
        $user = $this->getUser();
        $userId = $user->getUserIdentifier();
        
        $userEntity = $this->userRepository->findByEmail(\App\UserManagement\Domain\ValueObject\Email::fromString($userId));
        
        $teams = $this->queryBus->dispatch(new GetUserTeamsQuery($userEntity->id()->value()))
            ->last(HandledStamp::class)->getResult();

        return $this->json([
            'teams' => array_map(
                fn (Team $team) => $this->serializeTeam($team, $userEntity->id()),
                $teams
            ),
        ]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Post(
        path: '/api/teams',
        summary: 'Create a new team',
        tags: ['Teams']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['name'],
            properties: [
                new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 255, example: 'Family Team'),
                new OA\Property(property: 'description', type: 'string', example: 'Our family team for managing household tasks')
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'Team created successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'description', type: 'string', nullable: true)
            ]
        )
    )]
    public function create(
        #[MapRequestPayload] CreateTeamRequest $request
    ): JsonResponse {
        $user = $this->getUser();
        $userId = $user->getUserIdentifier();
        $userEntity = $this->userRepository->findByEmail(\App\UserManagement\Domain\ValueObject\Email::fromString($userId));

        $teamId = Uuid::generate()->value();

        $this->commandBus->dispatch(new CreateTeamCommand(
            $teamId,
            $request->name,
            $request->description,
            $userEntity->id()->value()
        ));

        return $this->json([
            'id' => $teamId,
            'name' => $request->name,
            'description' => $request->description
        ], Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'update', methods: ['PUT'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Put(
        path: '/api/teams/{id}',
        summary: 'Update team details',
        tags: ['Teams']
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', format: 'uuid')
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['name'],
            properties: [
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'description', type: 'string', nullable: true)
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Team updated successfully')]
    public function update(
        string $id,
        #[MapRequestPayload] UpdateTeamRequest $request
    ): JsonResponse {
        $user = $this->getUser();
        $userId = $user->getUserIdentifier();
        $userEntity = $this->userRepository->findByEmail(\App\UserManagement\Domain\ValueObject\Email::fromString($userId));

        $this->commandBus->dispatch(new UpdateTeamCommand(
            $id,
            $request->name,
            $request->description,
            $userEntity->id()->value()
        ));

        return $this->json(['message' => 'Team updated successfully']);
    }

    #[Route('/{id}/members', name: 'members', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Get(
        path: '/api/teams/{id}/members',
        summary: 'Get team members',
        tags: ['Teams']
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', format: 'uuid')
    )]
    #[OA\Response(
        response: 200,
        description: 'List of team members',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'members',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                            new OA\Property(property: 'userId', type: 'string', format: 'uuid'),
                            new OA\Property(property: 'userName', type: 'string'),
                            new OA\Property(property: 'userEmail', type: 'string'),
                            new OA\Property(property: 'role', type: 'string', enum: ['admin', 'member']),
                            new OA\Property(property: 'joinedAt', type: 'string', format: 'date-time')
                        ]
                    )
                )
            ]
        )
    )]
    public function members(string $id): JsonResponse
    {
        $teamId = Uuid::fromString($id);

        if (!$this->memberships->isMember($this->currentUserId(), $teamId)) {
            return $this->json(
                ['error' => 'Only team members can read the roster'],
                Response::HTTP_FORBIDDEN
            );
        }

        $members = $this->queryBus->dispatch(new GetTeamMembersQuery($id))
            ->last(HandledStamp::class)->getResult();

        $actor = $this->getUser();
        $canManagePhones = $actor instanceof User && $actor->isActive()
            && $this->memberships->isAdmin($this->currentUserId(), $teamId);
        $controls = $this->guardianSms->controls($teamId, $this->currentUserId());
        $payload = [
            'members' => array_map(function (TeamMembership $member) use ($controls, $canManagePhones): array {
                $data = $this->serializeMember($member, $canManagePhones);
                $id = $member->userId()->value();
                if (array_key_exists($id, $controls)) {
                    $data['guardianSmsRequired'] = $controls[$id];
                }

                return $data;
            }, $members),
        ];

        if ($this->memberships->isAdmin($this->currentUserId(), $teamId)) {
            $invitations = $this->queryBus->dispatch(new GetTeamInvitationsQuery($id))
                ->last(HandledStamp::class)->getResult();

            $payload['invitations'] = array_values(array_map(
                fn (TeamInvitation $invitation) => $this->serializeInvitation($invitation),
                array_filter($invitations, fn (TeamInvitation $invitation) => $invitation->status()->isPending())
            ));
        }

        return $this->json($payload, headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/{id}/invite', name: 'invite', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Post(
        path: '/api/teams/{id}/invite',
        summary: 'Invite a user to the team',
        tags: ['Teams']
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', format: 'uuid')
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'role'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'user@example.com'),
                new OA\Property(property: 'role', type: 'string', enum: ['admin', 'member'], example: 'member')
            ]
        )
    )]
    #[OA\Response(response: 201, description: 'Invitation sent successfully')]
    public function invite(
        string $id,
        #[MapRequestPayload] InviteToTeamRequest $request
    ): JsonResponse {
        $user = $this->getUser();
        $userId = $user->getUserIdentifier();
        $userEntity = $this->userRepository->findByEmail(\App\UserManagement\Domain\ValueObject\Email::fromString($userId));

        $invitationId = Uuid::generate()->value();

        $this->commandBus->dispatch(new InviteToTeamCommand(
            $invitationId,
            $id,
            $request->email,
            $request->role,
            $userEntity->id()->value()
        ));

        $invitation = $this->invitationRepository->findById(Uuid::fromString($invitationId));

        return $this->json([
            'message' => 'Invitation sent successfully',
            'invitationId' => $invitationId,
            'invitation' => $invitation === null ? null : $this->serializeInvitation($invitation),
        ], Response::HTTP_CREATED);
    }

    #[Route('/{id}/members/{userId}', name: 'remove_member', methods: ['DELETE'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Delete(
        path: '/api/teams/{id}/members/{userId}',
        summary: 'Remove a member from the team',
        tags: ['Teams']
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', format: 'uuid')
    )]
    #[OA\Parameter(
        name: 'userId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string', format: 'uuid')
    )]
    #[OA\Response(response: 200, description: 'Member removed successfully')]
    public function removeMember(string $id, string $userId): JsonResponse
    {
        $user = $this->getUser();
        $currentUserId = $user->getUserIdentifier();
        $userEntity = $this->userRepository->findByEmail(\App\UserManagement\Domain\ValueObject\Email::fromString($currentUserId));

        $this->commandBus->dispatch(new RemoveMemberCommand(
            $id,
            $userId,
            $userEntity->id()->value()
        ));

        return $this->json(['message' => 'Member removed successfully']);
    }

    #[Route('/invitations', name: 'my_invitations', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Get(
        path: '/api/teams/invitations',
        summary: 'Get current user invitations',
        tags: ['Teams']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of pending invitations for the current user',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'invitations',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                            new OA\Property(property: 'teamId', type: 'string', format: 'uuid'),
                            new OA\Property(property: 'teamName', type: 'string'),
                            new OA\Property(property: 'role', type: 'string'),
                            new OA\Property(property: 'token', type: 'string'),
                            new OA\Property(property: 'createdAt', type: 'string', format: 'date-time')
                        ]
                    )
                )
            ]
        )
    )]
    public function myInvitations(): JsonResponse
    {
        $user = $this->getUser();
        $email = $user->getUserIdentifier();

        $invitations = $this->queryBus->dispatch(new GetUserInvitationsQuery($email))
            ->last(HandledStamp::class)->getResult();

        return $this->json([
            'invitations' => array_map(fn(TeamInvitation $inv) => $this->serializeInvitation($inv), $invitations),
        ]);
    }

    #[Route('/invitations/{token}', name: 'invitation_by_token', methods: ['GET'])]
    #[OA\Get(
        path: '/api/teams/invitations/{token}',
        summary: 'Read the address a pending invitation was issued to',
        tags: ['Teams']
    )]
    #[OA\Parameter(
        name: 'token',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(response: 200, description: 'Pending invitation found')]
    #[OA\Response(response: 404, description: 'No pending invitation for this token')]
    public function invitationByToken(string $token): JsonResponse
    {
        $invitation = $this->invitationRepository->findByToken($token);

        if ($invitation === null || !$invitation->status()->isPending() || $invitation->isExpired()) {
            return $this->json(['error' => 'Invitation not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['email' => $invitation->email()->value()]);
    }

    #[Route('/invitations/{token}/accept', name: 'accept_invitation', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Post(
        path: '/api/teams/invitations/{token}/accept',
        summary: 'Accept a team invitation',
        tags: ['Teams']
    )]
    #[OA\Parameter(
        name: 'token',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(response: 200, description: 'Invitation accepted successfully')]
    public function acceptInvitation(string $token): JsonResponse
    {
        $user = $this->getUser();
        $userId = $user->getUserIdentifier();
        $userEntity = $this->userRepository->findByEmail(\App\UserManagement\Domain\ValueObject\Email::fromString($userId));

        $this->commandBus->dispatch(new AcceptInvitationCommand(
            $token,
            $userEntity->id()->value()
        ));

        return $this->json(['message' => 'Invitation accepted successfully']);
    }

    private function serializeTeam(Team $team, ?Uuid $forUserId = null): array
    {
        $data = [
            'id' => $team->id()->value(),
            'name' => $team->name()->value(),
            'description' => $team->description(),
            'createdBy' => $team->createdBy()->value(),
            'createdAt' => $team->createdAt()->format('c'),
            'updatedAt' => $team->updatedAt()?->format('c')
        ];

        if ($forUserId !== null) {
            $member = $this->memberships->find($team->id(), $forUserId);
            $data['role'] = $member?->role()->value();
        }

        return $data;
    }

    private function currentUserId(): Uuid
    {
        return $this->userRepository
            ->findByEmail(\App\UserManagement\Domain\ValueObject\Email::fromString($this->getUser()->getUserIdentifier()))
            ->id();
    }

    private function serializeMember(TeamMembership $member, bool $canManagePhones): array
    {
        $user = $this->userRepository->findById($member->userId());
        $own = $this->personalisations->of($member->userId());

        return [
            'id' => $member->id()->value(),
            'userId' => $member->userId()->value(),
            'userName' => $own->nickname() ?? $user?->name() ?? 'Unknown',
            'givenName' => $user?->name() ?? 'Unknown',
            'userEmail' => $user?->email()->value() ?? 'Unknown',
            'role' => $member->role()->value(),
            'joinedAt' => $member->joinedAt()->format('c'),
            'face' => $this->personalisations->face($own),
            ...($canManagePhones && $user?->isActive() && $user->phoneNumber() === null
                ? ['canAddPhoneNumber' => true] : []),
        ];
    }

    private function serializeInvitation(TeamInvitation $invitation): array
    {
        $token = $invitation->token();

        return [
            'id' => $invitation->id()->value(),
            'teamId' => $invitation->teamId()->value(),
            'teamName' => $this->teamRepository->findById($invitation->teamId())?->name()->value(),
            'email' => $invitation->email()->value(),
            'role' => $invitation->role()->value(),
            'token' => $token,
            'status' => $invitation->status()->value(),
            'createdAt' => $invitation->createdAt()->format('c'),
            'expiresAt' => $invitation->expiresAt()?->format('c'),
            'accountExists' => $this->userRepository->findByEmail($invitation->email()) !== null,
            'invitationUrl' => $token === null ? null : $this->invitationLink->forToken($token)
        ];
    }
}
