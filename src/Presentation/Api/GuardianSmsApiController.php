<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Shared\Domain\ValueObject\Uuid;
use App\UserManagement\Domain\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final readonly class GuardianSmsApiController
{
    public function __construct(private GuardianSmsPolicy $policy)
    {
    }

    #[Route('/api/teams/{teamId}/members/{childId}/guardian-sms', name: 'api_team_guardian_sms_update', methods: ['PUT'])]
    public function update(string $teamId, string $childId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        try {
            $team = Uuid::fromString(strtolower($teamId));
            $child = Uuid::fromString(strtolower($childId));
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        if ($request->getContentTypeFormat() !== 'json') {
            return new JsonResponse(['error' => 'invalid_required'], 415);
        }

        $raw = $request->getContent();
        $data = strlen($raw) <= 128 ? json_decode($raw, true) : null;
        $required = $data['required'] ?? null;
        if (!is_bool($required)) {
            return new JsonResponse(['error' => 'invalid_required'], 422);
        }

        try {
            $saved = $this->policy->setRequired($team, $actor->id(), $child, $required);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'missing_phone'], 422);
        }

        if (!$saved) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        return new JsonResponse(['required' => $required], headers: ['Cache-Control' => 'private, no-store']);
    }
}
