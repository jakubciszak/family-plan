<?php

declare(strict_types=1);

namespace App\Presentation\Command;

use App\Notifications\Communication\Application\Service\ScheduledSmsReminders;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:sms-reminders:run', description: 'Check scheduled SMS reminder rules for the current minute')]
final class RunSmsRemindersCommand extends Command
{
    public function __construct(private readonly ScheduledSmsReminders $reminders)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count eligible recipients without recording or sending any message');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $stats = $this->reminders->run($dryRun);
        if ($dryRun || $stats['accepted'] > 0 || $stats['failed'] > 0) {
            $output->writeln(sprintf('Eligible: %d; accepted by SMSAPI: %d; failed or unknown: %d.', $stats['eligible'], $stats['accepted'], $stats['failed']));
        }

        return $stats['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
