<?php

declare(strict_types=1);

namespace App\Presentation\Command;

use App\Notifications\Communication\Application\Service\EventWorkflowRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:event-workflows:run', description: 'Deliver recent, committed workflow events')]
final class RunEventWorkflowsCommand extends Command
{
    public function __construct(private readonly EventWorkflowRunner $runner)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $counts = $this->runner->run();
        if (array_sum($counts) > 0) {
            $output->writeln(sprintf('Dispatched: %d; skipped: %d; failed or unknown: %d.', $counts['dispatched'], $counts['skipped'], $counts['failed']));
        }

        return $counts['failed'] === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
