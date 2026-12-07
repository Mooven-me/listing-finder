<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\SearchRequest;
use App\Message\FetchSubTopicListingsMessage;
use Symfony\Component\Messenger\MessageBusInterface;

class SearchDispatcherService
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param list<string>|null $onlyProviders
     * @param list<string>      $excludeProviders
     */
    public function dispatchSearchJobs(
        SearchRequest $searchRequest,
        ?int $limitPerSubTopic = 25,
        ?array $onlyProviders = null,
        array $excludeProviders = [],
    ): int {
        $searchRequestId = $searchRequest->getId();
        if (null === $searchRequestId) {
            throw new \InvalidArgumentException('SearchRequest must be persisted before dispatching jobs.');
        }

        $onlySet = null;
        if (null !== $onlyProviders) {
            $onlySet = [];
            foreach ($onlyProviders as $p) {
                $normalized = strtolower(trim($p));
                if ('' !== $normalized) {
                    $onlySet[$normalized] = true;
                }
            }
        }

        $excludeSet = [];
        foreach ($excludeProviders as $p) {
            $normalized = strtolower(trim($p));
            if ('' !== $normalized) {
                $excludeSet[$normalized] = true;
            }
        }

        $dispatchedCount = 0;
        $limit = null !== $limitPerSubTopic && $limitPerSubTopic > 0 ? $limitPerSubTopic : null;

        foreach ($searchRequest->getGeneratedSubTopics() as $subTopic) {
            foreach ($searchRequest->getEnabledProviders() as $providerName) {
                $normalizedProvider = strtolower(trim($providerName));
                if (null !== $onlySet && !isset($onlySet[$normalizedProvider])) {
                    continue;
                }
                if (isset($excludeSet[$normalizedProvider])) {
                    continue;
                }

                $this->messageBus->dispatch(new FetchSubTopicListingsMessage(
                    searchRequestId: $searchRequestId,
                    subTopic: $subTopic,
                    providerName: $providerName,
                    limit: $limit,
                ));
                ++$dispatchedCount;
            }
        }

        return $dispatchedCount;
    }
}
