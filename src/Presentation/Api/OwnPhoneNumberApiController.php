<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\PhoneNumber;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/auth/phone-number', name: 'api_own_phone_number_')]
#[IsGranted('ROLE_USER')]
final readonly class OwnPhoneNumberApiController
{
    public function __construct(
        private UserRepositoryInterface $users,
        private GuardianSmsPolicy $guardianSms,
        private ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    #[Route('', name: 'get', methods: ['GET'])]
    public function get(#[CurrentUser] User $user): JsonResponse
    {
        return $this->reply($user);
    }

    #[Route('', name: 'update', methods: ['PUT'])]
    public function update(#[CurrentUser] User $user, Request $request): JsonResponse
    {
        if ($request->getContentTypeFormat() !== 'json') {
            return new JsonResponse(['error' => 'invalid_phone'], 415);
        }

        $raw = $request->getContent();
        $payload = strlen($raw) <= 512 ? json_decode($raw, true) : null;
        if (!is_array($payload) || !array_key_exists('phoneNumber', $payload)) {
            return new JsonResponse(['error' => 'invalid_phone'], 422);
        }

        $input = $payload['phoneNumber'];
        if ($input !== null && (!is_string($input) || strlen($input) > 40)) {
            return new JsonResponse(['error' => 'invalid_phone'], 422);
        }

        try {
            $number = $input === null || trim($input) === '' ? null : PhoneNumber::normalize($input);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'invalid_phone'], 422);
        }

        // Reload the managed account; some authentication providers hold a detached user.
        $account = $this->users->findById($user->id());
        if ($account === null) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        if ($account->phoneNumber() !== $number) {
            WorkflowPeopleEvents::during($this->workflowEvents, function () use ($account, $number): void {
                $account->updatePhoneNumber($number);
                $this->users->save($account);
                $this->workflowEvents?->forSelf('user.phone_updated', $account->id());
            });
        }

        return $this->reply($account);
    }

    private function reply(User $account): JsonResponse
    {
        return new JsonResponse([
            'phoneNumber' => $account->phoneNumber(),
            'guardianSmsRequired' => $this->guardianSms->requires($account->id()),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }
}
