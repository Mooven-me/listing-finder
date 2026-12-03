<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RunLeBonCoinCronTasksMessage;
use App\Repository\CronTaskRepository;
use App\Service\SearchDispatcherService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class RunLeBonCoinCronTasksHandler
{
    public function __construct(
        private readonly CronTaskRepository $cronTaskRepository,
        private readonly SearchDispatcherService $searchDispatcher,
        private readonly EntityManagerInterface $entityManager,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{tasks_executed: int, messages_dispatched: int}
     */
    public function __invoke(RunLeBonCoinCronTasksMessage $message): array
    {
        $lock = $this->lockFactory->createLock('cron-leboncoin-runner', 60.0);
        if (!$lock->acquire(false)) {
            return ['tasks_executed' => 0, 'messages_dispatched' => 0];
        }

        try {
            $now = new \DateTimeImmutable();
            $cronTasks = $message->forceAll
                ? $this->cronTaskRepository->findAllOrdered()
                : $this->cronTaskRepository->findDueLeBonCoinTasks($now);

            $tasksExecuted = 0;
            $messagesDispatched = 0;
            $dirty = false;

            foreach ($cronTasks as $cronTask) {
                if (!$cronTask->hasLeBonCoinEnabled()) {
                    if (null !== $cronTask->getLeboncoinNextRunAt()) {
                        $cronTask->disableLeBonCoinSchedule();
                        $dirty = true;
                    }

                    continue;
                }

                $searchRequest = $cronTask->getSearchRequest();
                $dispatched = $this->searchDispatcher->dispatchSearchJobs(
                    $searchRequest,
                    $cronTask->getLimitPerSubTopic(),
                    onlyProviders: ['leboncoin'],
                );

                $cronTask->markLeBonCoinExecuted($now);
                $dirty = true;
                ++$tasksExecuted;
                $messagesDispatched += $dispatched;

                $this->logger->info('Executed dedicated 24-hour LeBonCoin cron search for topic "{topic}".', [
                    'cronTaskId' => $cronTask->getId(),
                    'searchRequestId' => $searchRequest->getId(),
                    'topic' => $searchRequest->getTopic(),
                    'dispatchedMessages' => $dispatched,
                    'nextRunAt' => $cronTask->getLeboncoinNextRunAt()?->format(\DateTimeInterface::ATOM),
                ]);
            }

            if ($dirty) {
                $this->entityManager->flush();
            }

            return [
                'tasks_executed' => $tasksExecuted,
                'messages_dispatched' => $messagesDispatched,
            ];
        } finally {
            $lock->release();
        }
    }
}
