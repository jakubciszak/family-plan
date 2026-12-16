<?php

declare(strict_types=1);

namespace App\Presentation\Command;

use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Shared\Domain\ValueObject\Uuid;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:guardian-sms:grant', description: 'Provision or revoke a verified guardian relationship for group SMS')]
final class ManageGuardianSmsGrantCommand extends Command
{
    public function __construct(private readonly GuardianSmsPolicy $policy)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('team', InputArgument::REQUIRED)
            ->addArgument('guardian', InputArgument::REQUIRED)
            ->addArgument('child', InputArgument::REQUIRED)
            ->addOption('verified', null, InputOption::VALUE_NONE, 'Confirm the verified guardian relationship and child account')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'Expiry YYYY-MM-DD, midnight Warsaw, no later than adulthood')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Remove the grant immediately');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $team = Uuid::fromString($input->getArgument('team'));
            $guardian = Uuid::fromString($input->getArgument('guardian'));
            $child = Uuid::fromString($input->getArgument('child'));
            if ($input->getOption('revoke')) {
                $this->policy->revoke($team, $guardian, $child);
                $output->writeln('Guardian SMS grant revoked.');
                return Command::SUCCESS;
            }

            $until = $input->getOption('until');
            $date = is_string($until) ? DateTimeImmutable::createFromFormat('!Y-m-d', $until, new DateTimeZone('Europe/Warsaw')) : false;
            if (!$input->getOption('verified') || $date === false || $date->format('Y-m-d') !== $until) {
                $output->writeln('Verification and a valid --until date are required. No settings have changed.');
                return Command::INVALID;
            }

            $this->policy->grant($team, $guardian, $child, $date);
            $output->writeln('Verified grant saved; mandatory SMS is off until the guardian enables it.');
            return Command::SUCCESS;
        } catch (\InvalidArgumentException) {
            $output->writeln('Invalid relationship or expiry. No settings have changed.');
            return Command::INVALID;
        }
    }
}
