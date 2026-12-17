<?php

declare(strict_types=1);

namespace App\Allowance\Application\Command;

final readonly class RemoveAllowanceRuleCommand
{
    public function __construct(
        public string $teamId,
        public string $pointsAccount,
        public ?string $actorId = null,
    ) {
    }
}
