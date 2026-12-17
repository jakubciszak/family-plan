<?php

declare(strict_types=1);

namespace App\Presentation\Api\EventListener;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\UserManagement\Domain\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\FormLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\JsonLoginAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final readonly class WorkflowAccountSessionListener
{
    public function __construct(private WorkflowPeopleEvents $events)
    {
    }

    #[AsEventListener(priority: -100)]
    public function login(LoginSuccessEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        $authenticator = $event->getAuthenticator();
        $isExplicitLogin = match ($route) {
            'app_login' => $authenticator instanceof FormLoginAuthenticator,
            'api_auth_login', 'api_auth_token' => $authenticator instanceof JsonLoginAuthenticator,
            default => false,
        };
        $user = $event->getUser();
        if ($isExplicitLogin && $user instanceof User) {
            $this->events->sessionEvent('user.logged_in', $user->id());
        }
    }

    #[AsEventListener(priority: -100)]
    public function logout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if ($event->getRequest()->attributes->get('_route') === 'app_logout' && $user instanceof User) {
            $this->events->sessionEvent('user.logged_out', $user->id());
        }
    }
}
