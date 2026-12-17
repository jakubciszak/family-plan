<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Presentation\Api\Dto\Auth\RegisterUserRequest;
use App\Presentation\Api\Dto\Auth\ChangePasswordRequest;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Application\Service\DefaultTeamProvisioner;
use App\UserManagement\Application\Command\RegisterUserCommand;
use App\UserManagement\Application\Handler\RegisterUserHandler;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Email;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/auth', name: 'api_auth_')]
#[OA\Tag(name: 'Authentication')]
class AuthApiController extends AbstractController
{
    public function __construct(
        private readonly RegisterUserHandler $registerUserHandler,
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly DefaultTeamProvisioner $defaultTeam,
        private readonly bool $requireEmailActivation = true,
        private readonly ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }
    #[Route('/login', name: 'login', methods: ['POST'])]
    #[OA\Post(
        path: '/api/auth/login',
        summary: 'Login user',
        tags: ['Authentication']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'password'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'admin@familyplan.local'),
                new OA\Property(property: 'password', type: 'string', format: 'password', example: 'admin123'),
                new OA\Property(property: '_remember_me', type: 'boolean', example: true)
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Login successful',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'message', type: 'string', example: 'Login successful'),
                new OA\Property(
                    property: 'user',
                    properties: [
                        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'email', type: 'string', format: 'email'),
                        new OA\Property(property: 'role', type: 'string')
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 401,
        description: 'Invalid credentials',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Invalid credentials')
            ]
        )
    )]
    public function login(): JsonResponse
    {
        // This is handled by Symfony Security, but we can return success here
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->json([
                'error' => 'Invalid credentials'
            ], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json([
            'message' => 'Login successful',
            'user' => [
                'id' => $user->id()->value(),
                'name' => $user->name(),
                'email' => $user->email()->value(),
                'role' => $user->role()->value,
            ],
        ]);
    }

    #[Route('/token', name: 'token', methods: ['POST'])]
    #[OA\Post(
        path: '/api/auth/token',
        summary: 'Exchange credentials for a JWT access token and a refresh token',
        tags: ['Authentication']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'password'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'password', type: 'string', format: 'password')
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Access token issued',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'token', type: 'string'),
                new OA\Property(property: 'refresh_token', type: 'string'),
                new OA\Property(
                    property: 'user',
                    properties: [
                        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'email', type: 'string', format: 'email'),
                        new OA\Property(property: 'role', type: 'string')
                    ],
                    type: 'object'
                )
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Invalid credentials')]
    public function token(): never
    {
        throw new \LogicException('Handled by the api_token firewall.');
    }

    #[Route('/me', name: 'current_user', methods: ['GET'])]
    #[OA\Get(
        path: '/api/auth/me',
        summary: 'Get current user',
        tags: ['Authentication']
    )]
    #[OA\Response(
        response: 200,
        description: 'Current user information',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'role', type: 'string')
            ]
        )
    )]
    #[OA\Response(
        response: 401,
        description: 'Not authenticated',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Not authenticated')
            ]
        )
    )]
    public function currentUser(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json([
                'error' => 'Not authenticated'
            ], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json([
            'id' => $user->id()->value(),
            'name' => $user->name(),
            'email' => $user->email()->value(),
            'role' => $user->role()->value,
        ]);
    }

    #[Route('/logout', name: 'logout', methods: ['POST'])]
    #[OA\Post(
        path: '/api/auth/logout',
        summary: 'Logout user',
        tags: ['Authentication']
    )]
    #[OA\Response(
        response: 200,
        description: 'Logout successful',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'message', type: 'string', example: 'Logout successful')
            ]
        )
    )]
    public function logout(
        Request $request,
        TokenStorageInterface $tokenStorage,
        RememberMeHandlerInterface $rememberMeHandler
    ): JsonResponse {
        $user = $tokenStorage->getToken()?->getUser();
        $tokenStorage->setToken(null);
        $rememberMeHandler->clearRememberMeCookie();

        if ($request->hasSession()) {
            $request->getSession()->invalidate();
        }

        if ($user instanceof User) {
            $this->workflowEvents?->sessionEvent('user.logged_out', $user->id());
        }
        return $this->json([
            'message' => 'Logout successful'
        ]);
    }

    #[Route('/register', name: 'register', methods: ['POST'])]
    #[OA\Post(
        path: '/api/auth/register',
        summary: 'Register new user',
        tags: ['Authentication']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['name', 'email', 'password'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'John Doe'),
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
                new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 8, example: 'securePassword123'),
                new OA\Property(property: 'phoneNumber', type: 'string', nullable: true, example: '+48123456789'),
                new OA\Property(property: 'inviteToken', type: 'string', nullable: true, description: 'Token of the invitation being taken up, if the account is joining a team')
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'User registered successfully. Check your email for activation link.',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'message', type: 'string', example: 'User registered successfully. Check your email for activation link.'),
                new OA\Property(property: 'id', type: 'string', format: 'uuid')
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Validation error or user already exists',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'User with this email already exists')
            ]
        )
    )]
    public function register(#[MapRequestPayload] RegisterUserRequest $request): JsonResponse
    {
        try {
            $id = Uuid::generate()->value();
            $command = new RegisterUserCommand(
                $id,
                $request->name,
                $request->email,
                $request->password,
                $request->phoneNumber
            );

            WorkflowPeopleEvents::during($this->workflowEvents, function () use ($command, $request, $id): void {
                ($this->registerUserHandler)($command);
                $userId = Uuid::fromString($id);
                $this->defaultTeam->provisionFor($userId, Email::fromString($request->email), $request->inviteToken);
                $this->workflowEvents?->forSelf('user.registered', $userId);
                if (!$this->requireEmailActivation) {
                    $this->workflowEvents?->forSelf('user.activated', $userId);
                }
            });

            return $this->json([
                'message' => $this->requireEmailActivation
                    ? 'User registered successfully. Check your email for activation link.'
                    : 'User registered successfully. You can log in now.',
                'activationRequired' => $this->requireEmailActivation,
                'id' => $id
            ], Response::HTTP_CREATED);
        } catch (\DomainException $e) {
            return $this->json([
                'error' => $e->getMessage()
            ], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->json([
                'error' => 'Registration failed: ' . $e->getMessage()
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/change-password', name: 'change_password', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Post(
        path: '/api/auth/change-password',
        summary: 'Change the password of the signed in account',
        tags: ['Authentication']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['currentPassword', 'newPassword'],
            properties: [
                new OA\Property(property: 'currentPassword', type: 'string', format: 'password'),
                new OA\Property(property: 'newPassword', type: 'string', format: 'password', minLength: 8)
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Password changed')]
    #[OA\Response(response: 400, description: 'Current password does not match')]
    public function changePassword(#[MapRequestPayload] ChangePasswordRequest $request): JsonResponse
    {
        $user = $this->userRepository->findByEmail(
            Email::fromString($this->getUser()->getUserIdentifier())
        );

        if ($user === null || !$this->passwordHasher->isPasswordValid($user, $request->currentPassword)) {
            return $this->json(
                ['error' => 'Current password is incorrect'],
                Response::HTTP_BAD_REQUEST
            );
        }

        WorkflowPeopleEvents::during($this->workflowEvents, function () use ($user, $request): void {
            $user->changePassword($this->passwordHasher->hashPassword($user, $request->newPassword));
            $this->userRepository->save($user);
            $this->workflowEvents?->forSelf('user.password_changed', $user->id());
        });

        return $this->json(['message' => 'Password changed successfully']);
    }

    #[Route('/activate/{token}', name: 'activate', methods: ['GET', 'POST'])]
    #[OA\Get(
        path: '/api/auth/activate/{token}',
        summary: 'Activate user account',
        tags: ['Authentication']
    )]
    #[OA\Parameter(
        name: 'token',
        in: 'path',
        required: true,
        description: 'Activation token',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Account activated successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'message', type: 'string', example: 'Account activated successfully')
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid or expired activation token',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Invalid activation token')
            ]
        )
    )]
    public function activate(string $token): JsonResponse
    {
        try {
            // Find user by activation token
            $user = $this->userRepository->findByActivationToken($token);

            if ($user === null) {
                return $this->json([
                    'error' => 'Invalid activation token'
                ], Response::HTTP_BAD_REQUEST);
            }

            if ($user->isActive()) {
                return $this->json([
                    'message' => 'Account is already active'
                ], Response::HTTP_OK);
            }

            WorkflowPeopleEvents::during($this->workflowEvents, function () use ($user, $token): void {
                $user->activate($token);
                $this->userRepository->save($user);
                $this->workflowEvents?->forSelf('user.activated', $user->id());
            });

            return $this->json([
                'message' => 'Account activated successfully'
            ], Response::HTTP_OK);
        } catch (\DomainException $e) {
            return $this->json([
                'error' => $e->getMessage()
            ], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $e) {
            return $this->json([
                'error' => 'Activation failed: ' . $e->getMessage()
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
