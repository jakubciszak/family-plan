<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\PhoneNumber;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final readonly class TeamMemberPhoneNumberApiController
{
    public function __construct(
        private TeamMembershipRepositoryInterface $memberships,
        private UserRepositoryInterface $users,
        private ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    #[Route('/api/teams/{teamId}/members/{userId}/phone-number', name: 'api_team_member_phone_number_add', methods: ['PUT'])]
    public function add(string $teamId, string $userId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        try {
            $team = Uuid::fromString(strtolower($teamId));
            $member = Uuid::fromString(strtolower($userId));
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        if (!$actor->isActive() || !$this->memberships->isAdmin($actor->id(), $team)) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        if (!$this->memberships->isMember($member, $team) || !$this->users->findById($member)?->isActive()) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        if ($request->getContentTypeFormat() !== 'json') {
            return new JsonResponse(['error' => 'invalid_phone'], 415);
        }

        $raw = $request->getContent();
        $data = strlen($raw) <= 512 ? json_decode($raw, true) : null;
        $input = $data['phoneNumber'] ?? null;
        if (!is_string($input) || strlen($input) > 40) {
            return new JsonResponse(['error' => 'invalid_phone'], 422);
        }

        try {
            $number = PhoneNumber::normalize($input);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'invalid_phone'], 422);
        }

        $saved = WorkflowPeopleEvents::during($this->workflowEvents, function () use ($team, $member, $number): bool {
            if (!$this->users->addPhoneNumberIfMissing($member, $number)) {
                return false;
            }
            $this->workflowEvents?->forMember('user.phone_updated', $team, $member);
            return true;
        });
        if (!$saved) {
            return new JsonResponse(['error' => 'phone_already_set'], 409);
        }

        return new JsonResponse(['canAddPhoneNumber' => false], headers: ['Cache-Control' => 'private, no-store']);
    }
}
