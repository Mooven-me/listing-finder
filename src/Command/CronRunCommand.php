<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\RunDueCronTasksMessage;
use App\Message\RunLeBonCoinCronTasksMessage;
use App\MessageHandler\RunDueCronTasksHandler;
use App\MessageHandler\RunLeBonCoinCronTasksHandler;
use App\Repository\CronTaskRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:cron:run',
    description: 'Execute due recurring cron tasks (6h standard providers + dedicated 24h LeBonCoin cron).',
)]
class CronRunCommand extends Command
{
    public function __construct(
        private readonly RunDueCronTasksHandler $runDueCronTasksHandler,
        private readonly RunLeBonCoinCronTasksHandler $runLeBonCoinCronTasksHandler,
        private readonly CronTaskRepository $cronTaskRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Force execution of all active standard cron tasks regardless of nextRunAt')
            ->addOption('force-leboncoin', null, InputOption::VALUE_NONE, 'Also force execution of the dedicated 24-hour LeBonCoin cron tasks');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $forceAll = (bool) $input->getOption('force');
        $forceLeBonCoin = (bool) $input->getOption('force-leboncoin');

        $io->title('Listing Finder - Recurring Cron Runner');

        $stats = ($this->runDueCronTasksHandler)(new RunDueCronTasksMessage(forceAll: $forceAll));
        $lbcStats = ($this->runLeBonCoinCronTasksHandler)(new RunLeBonCoinCronTasksMessage(forceAll: $forceLeBonCoin));

        $tasks = $this->cronTaskRepository->findAllOrdered();
        if ([] !== $tasks) {
            $rows = [];
            foreach ($tasks as $task) {
                $sr = $task->getSearchRequest();
                $rows[] = [
                    (string) $task->getId(),
                    (string) $sr->getId(),
                    $sr->getTopic(),
                    sprintf('Every %d min', $task->getIntervalMinutes()),
                    (string) $task->getRunCount(),
                    $task->getLastRunAt()?->format('Y-m-d H:i:s') ?? 'N/A',
                    $task->getNextRunAt()->format('Y-m-d H:i:s'),
                    $task->hasLeBonCoinEnabled() ? ($task->getLeboncoinNextRunAt()?->format('Y-m-d H:i:s') ?? 'N/A') : 'Off',
                ];
            }

            $io->table(
                ['Cron ID', 'Search ID', 'Topic', 'Interval', 'Runs', 'Last Run', 'Next Run', 'LeBonCoin 24h Next'],
                $rows,
            );
        }

        $totalTasks = $stats['tasks_executed'] + $lbcStats['tasks_executed'];
        $totalMessages = $stats['messages_dispatched'] + $lbcStats['messages_dispatched'];

        $io->success(sprintf(
            'Cron sweep finished: %d cron task(s) executed (%d standard, %d LeBonCoin 24h), %d provider search message(s) dispatched.',
            $totalTasks,
            $stats['tasks_executed'],
            $lbcStats['tasks_executed'],
            $totalMessages,
        ));

        return Command::SUCCESS;
    }
}
