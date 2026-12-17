<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Notifications\Communication\Domain\Workflow\WorkflowDraft;
use App\Notifications\Communication\Domain\Workflow\WorkflowEventCatalog;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowDraftStore;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowPublicationStore;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/teams/{teamId}/communication-workflows', name: 'api_team_communication_workflow_')]
#[IsGranted('ROLE_USER')]
final class CommunicationWorkflowApiController extends AbstractController
{
    public function __construct(
        private readonly TeamMembershipRepositoryInterface $memberships,
        private readonly WorkflowDraftStore $drafts,
        private readonly WorkflowPublicationStore $publications,
        private readonly ClockInterface $clock,
        private readonly ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $teamId, #[CurrentUser] User $actor): JsonResponse
    {
        $team = $this->verifiedTeam($teamId, $actor);
        return $this->privateJson(['drafts' => $this->drafts->all($team), 'publications' => $this->publications->all($team), 'catalog' => [
            'events' => WorkflowEventCatalog::events(), 'eventGroups' => WorkflowEventCatalog::groups(),
            'liveEvents' => WorkflowEventCatalog::liveEvents(),
            'segments' => WorkflowDraft::SEGMENTS,
        ]]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(string $teamId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        $team = $this->verifiedTeam($teamId, $actor);
        try {
            $draft = WorkflowDraft::parse($this->input($request)['definition'] ?? []);
        } catch (\InvalidArgumentException | \TypeError) {
            return $this->privateJson(['error' => 'invalid_draft'], 422);
        }

        return $this->privateJson($this->drafts->create($team, $draft), 201);
    }

    #[Route('/preview', name: 'preview', methods: ['POST'])]
    public function preview(string $teamId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        $this->verifiedTeam($teamId, $actor);
        try {
            $body = $this->input($request);
            $draft = WorkflowDraft::parse($body['definition'] ?? []);
            $preview = WorkflowDraft::preview($draft, $body['sample'] ?? []);
        } catch (\InvalidArgumentException | \TypeError) {
            return $this->privateJson(['error' => 'invalid_draft'], 422);
        }

        return $this->privateJson($preview);
    }

    #[Route('/{draftId}', name: 'update', methods: ['PUT'])]
    public function update(string $teamId, string $draftId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        $team = $this->verifiedTeam($teamId, $actor);
        $id = $this->uuid($draftId);
        try {
            $body = $this->input($request);
            $draft = WorkflowDraft::parse($body['definition'] ?? []);
            $revision = $body['revision'] ?? null;
            if (!is_int($revision) || $revision < 1) {
                throw new \InvalidArgumentException();
            }
        } catch (\InvalidArgumentException | \TypeError) {
            return $this->privateJson(['error' => 'invalid_draft'], 422);
        }

        $saved = $this->drafts->update($team, $id, $revision, $draft);
        return $saved === null ? $this->privateJson(['error' => 'draft_not_current'], 409) : $this->privateJson($saved);
    }

    #[Route('/{draftId}/publish', name: 'publish', methods: ['POST'])]
    public function publish(string $teamId, string $draftId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        $team = $this->verifiedTeam($teamId, $actor);
        $id = $this->uuid($draftId);
        try {
            $revision = $this->input($request)['revision'] ?? null;
            if (!is_int($revision) || $revision < 1) {
                throw new \InvalidArgumentException();
            }
            $published = WorkflowPeopleEvents::during($this->workflowEvents, function () use ($team, $id, $actor, $revision): ?array {
                $this->workflowEvents?->lockWorkflowDraft($team, $id);
                $previous = $this->publications->all($team)[$id->value()] ?? null;
                $result = $this->publications->publish($team, $id, $actor->id(), $revision, $this->clock->now());
                if ($result !== null && ($previous['generation'] ?? null) !== $result['generation']) {
                    $this->workflowEvents?->forMember('workflow.published', $team, $actor->id(), $id);
                }
                return $result;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->privateJson(['error' => 'live_segment_in_use'], 409);
        } catch (\InvalidArgumentException) {
            return $this->privateJson(['error' => 'unsupported_live_workflow'], 422);
        }

        return $published === null ? $this->privateJson(['error' => 'draft_not_current'], 409) : $this->privateJson($published);
    }

    #[Route('/{draftId}/pause', name: 'pause', methods: ['POST'])]
    public function pause(string $teamId, string $draftId, #[CurrentUser] User $actor, Request $request): JsonResponse
    {
        $team = $this->verifiedTeam($teamId, $actor);
        $id = $this->uuid($draftId);
        try {
            $generation = $this->input($request)['generation'] ?? null;
            if (!is_string($generation)) {
                throw new \InvalidArgumentException();
            }
            $paused = WorkflowPeopleEvents::during($this->workflowEvents, function () use ($team, $id, $actor, $generation): ?array {
                $this->workflowEvents?->lockWorkflowDraft($team, $id);
                $previous = $this->publications->all($team)[$id->value()] ?? null;
                $result = $this->publications->pause($team, $id, Uuid::fromString($generation), $this->clock->now());
                if ($result !== null && ($previous['active'] ?? false)) {
                    $this->workflowEvents?->forMember('workflow.paused', $team, $actor->id(), $id);
                }
                return $result;
            });
        } catch (\InvalidArgumentException) {
            return $this->privateJson(['error' => 'invalid_publication'], 422);
        }

        return $paused === null ? $this->privateJson(['error' => 'draft_not_current'], 409) : $this->privateJson($paused);
    }

    private function verifiedTeam(string $id, User $actor): Uuid
    {
        $team = $this->uuid($id);
        if (!$actor->isActive() || !$this->memberships->isAdmin($actor->id(), $team)) {
            throw $this->createAccessDeniedException('Only a group administrator can manage communication drafts');
        }

        return $team;
    }

    private function uuid(string $id): Uuid
    {
        try {
            return Uuid::fromString(strtolower($id));
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException();
        }
    }

    private function input(Request $request): array
    {
        $raw = $request->getContent();
        if ($request->getContentTypeFormat() !== 'json' || strlen($raw) > 32000) {
            throw new \InvalidArgumentException();
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function privateJson(array $payload, int $status = 200): JsonResponse
    {
        return $this->json($payload, $status, headers: ['Cache-Control' => 'private, no-store']);
    }
}
