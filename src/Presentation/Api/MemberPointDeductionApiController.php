<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\PointsManagement\Domain\Service\PointsLedger;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\Period\ClosedWeeksInterface;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\Repository\TeamRepositoryInterface;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final readonly class MemberPointDeductionApiController
{
    public function __construct(
        private TeamMembershipRepositoryInterface $memberships,
        private TeamRepositoryInterface $teams,
        private UserRepositoryInterface $users,
        private PointsLedger $ledger,
        private ClosedWeeksInterface $closedWeeks,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/points/members/{userId}/deduction-options', name: 'api_member_point_deduction_options', methods: ['GET'])]
    public function options(string $userId, #[CurrentUser] User $actor): JsonResponse
    {
        try {
            $member = Uuid::fromString(strtolower($userId));
        } catch (\InvalidArgumentException) {
            return $this->respond(['error' => 'not_found'], 404);
        }

        $teams = [];
        if ($actor->isActive() && !$actor->id()->equals($member) && $this->users->findById($member)?->isActive()) {
            foreach ($this->memberships->ofUser($member) as $membership) {
                $id = $membership->teamId();
                if ($this->memberships->isAdmin($actor->id(), $id) && ($team = $this->teams->findById($id)) !== null) {
                    $teams[] = ['id' => $id->value(), 'name' => $team->name()->value()];
                }
            }
        }

        return $this->respond(['teams' => $teams, 'requestId' => $teams === [] ? null : Uuid::generate()->value()]);
    }

    #[Route('/api/teams/{teamId}/members/{userId}/point-deductions', name: 'api_member_point_deduction_create', methods: ['POST'])]
    public function create(string $teamId, string $userId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        try {
            $team = Uuid::fromString(strtolower($teamId));
            $member = Uuid::fromString(strtolower($userId));
        } catch (\InvalidArgumentException) {
            return $this->respond(['error' => 'not_found'], 404);
        }

        if (!$actor->isActive() || $actor->id()->equals($member) || !$this->memberships->isAdmin($actor->id(), $team)) {
            return $this->respond(['error' => 'forbidden'], 403);
        }
        if (!$this->memberships->isMember($member, $team) || !$this->users->findById($member)?->isActive()) {
            return $this->respond(['error' => 'not_found'], 404);
        }
        if ($request->getContentTypeFormat() !== 'json') {
            return $this->respond(['error' => 'invalid_deduction'], 415);
        }

        $raw = $request->getContent();
        $data = strlen($raw) <= 4096 ? json_decode($raw, true) : null;
        $amount = $data['points'] ?? null;
        $reason = $data['reason'] ?? null;
        $id = $data['requestId'] ?? null;
        if (!is_int($amount) || $amount > -1 || $amount < -10000 || !is_string($reason) || !is_string($id)) {
            return $this->respond(['error' => 'invalid_deduction'], 422);
        }
        $reason = preg_replace('/^\s+|\s+$/u', '', $reason);
        if ($reason === '' || $reason === null || mb_strlen($reason) > 255 || preg_match('/[\p{C}]/u', $reason)) {
            return $this->respond(['error' => 'invalid_deduction'], 422);
        }
        try {
            $requestId = Uuid::fromString(strtolower($id));
        } catch (\InvalidArgumentException) {
            return $this->respond(['error' => 'invalid_deduction'], 422);
        }

        // Match the existing points calendar's date zone and never backdate an entry.
        $day = $this->clock->now();
        try {
            $entry = $this->ledger->deduct($member, $team, $actor->id(), $requestId, $amount, $reason, $day, function () use ($member, $day): void {
                if ($this->closedWeeks->isClosedFor($member, $day)) {
                    throw new \DomainException('week_closed');
                }
            });
        } catch (UniqueConstraintViolationException) {
            return $this->respond(['error' => 'deduction_conflict'], 409);
        } catch (\DomainException $error) {
            return $this->respond(['error' => $error->getMessage() === 'week_closed' ? 'week_closed' : 'deduction_conflict'], 409);
        }

        return $this->respond(['id' => $entry->id()->value(), 'date' => $entry->bookedAt()->format('Y-m-d')], 201);
    }

    private function respond(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'private, no-store']);
    }
}
