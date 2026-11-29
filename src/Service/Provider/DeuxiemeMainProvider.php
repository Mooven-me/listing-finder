<?php

declare(strict_types=1);

namespace App\Service\Provider;

use App\Dto\Provider\FetchedListingDto;
use App\Dto\Provider\ListingDetailsDto;
use App\Dto\Provider\ProviderOptionDefinition;
use Symfony\Component\DomCrawler\Crawler;

class DeuxiemeMainProvider extends AbstractHttpListingProvider
{
    private const BASE_URL = 'https://www.2ememain.be';
    private const ITEMS_PER_PAGE = 30;
    private const MIN_REQUEST_INTERVAL_MS = 1500;
    private const BLOCK_COOLDOWN_SECONDS = 900;

    /** @var list<string> */
    private const NEW_CONDITION_VALUES = ['new', 'neuf', 'nieuw', 'brand new', 'tout neuf'];

    public function getName(): string
    {
        return '2ememain';
    }

    public function requiresDetailEnrichment(string $currentDescription): bool
    {
        return '' === trim($currentDescription);
    }

    /**
     * @return list<ProviderOptionDefinition>
     */
    public function getOptionDefinitions(): array
    {
        return [
            new ProviderOptionDefinition(
                name: 'sort',
                label: 'Search Ranking',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'relevance',
                choices: [
                    'relevance' => 'Relevance (Default)',
                    'newest' => 'Newest First',
                    'price_asc' => 'Price: Low to High',
                ],
            ),
            new ProviderOptionDefinition(
                name: 'owner_type',
                label: 'Seller Type',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'private',
                choices: [
                    'private' => 'Private Individuals Only (Default)',
                    'all' => 'All Second-Hand Sellers',
                ],
                help: 'Strictly locked to used / refurbished items (brand-new retail excluded).',
            ),
            new ProviderOptionDefinition(
                name: 'allow_shipping',
                label: 'Prefer Deliverable Listings',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
                help: 'Prioritize listings offering parcel shipping (Mondial Relay / Bpost).',
            ),
            new ProviderOptionDefinition(
                name: 'exclude_sold',
                label: 'Exclude Reserved / Sold Ads',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
            ),
            new ProviderOptionDefinition(
                name: 'min_price',
                label: 'Min Price (EUR)',
                type: ProviderOptionDefinition::TYPE_NUMBER,
                default: null,
                placeholder: 'Optional',
                min: 1,
                max: 100000,
            ),
        ];
    }

    public function fetchListingDetails(string $url): ?ListingDetailsDto
    {
        $cleanUrl = trim($url);
        if ('' === $cleanUrl || !str_starts_with($cleanUrl, 'http')) {
            return null;
        }

        if ($this->providerHealth?->isCoolingDown($this->getName())) {
            return new ListingDetailsDto(rateLimited: true);
        }

        try {
            $this->providerHealth?->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);

            $response = $this->httpClient->request('GET', $cleanUrl, [
                'timeout' => 10.0,
                'headers' => $this->defaultHeaders(),
            ]);

            $statusCode = $response->getStatusCode();
            if (\in_array($statusCode, [404, 410], true)) {
                return new ListingDetailsDto(isSoldOrUnavailable: true);
            }

            if (\in_array($statusCode, [403, 429], true)) {
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on 2ememain ad page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            if (200 !== $statusCode) {
                return null;
            }

            $html = $response->getContent(false);
            if ('' === trim($html)) {
                return null;
            }

            if ($this->isAntiBotChallengeHtml($html, ['__NEXT_DATA__', 'application/ld+json'])) {
                $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on 2ememain ad page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            $crawler = new Crawler($html, self::BASE_URL);
            $nextNode = $crawler->filter('script#__NEXT_DATA__');
            if ($nextNode->count() > 0) {
                try {
                    /** @var mixed $decoded */
                    $decoded = $this->decoder->decode($nextNode->text(''), 'json');
                } catch (\Throwable) {
                    $decoded = null;
                }

                if (\is_array($decoded)) {
                    $listing = $decoded['props']['pageProps']['listing'] ?? null;
                    if (\is_array($listing)) {
                        $isSold = true === ($listing['reserved'] ?? false)
                            || 'RESERVED' === strtoupper((string) ($listing['priceInfo']['priceType'] ?? ''))
                            || 'CLOSED' === strtoupper((string) ($listing['status'] ?? ''));

                        $desc = isset($listing['description']) && \is_string($listing['description']) && '' !== trim($listing['description'])
                            ? trim($listing['description'])
                            : null;

                        $attributes = [];
                        $condition = null;
                        if (isset($listing['attributes']) && \is_array($listing['attributes'])) {
                            foreach ($listing['attributes'] as $attr) {
                                if (!\is_array($attr)) {
                                    continue;
                                }
                                $k = trim((string) ($attr['key'] ?? ''));
                                $v = trim((string) ($attr['value'] ?? ''));
                                if ('' !== $k && '' !== $v) {
                                    $attributes[$k] = $v;
                                    if ('condition' === strtolower($k)) {
                                        $condition = $v;
                                    }
                                }
                            }
                        }

                        return new ListingDetailsDto(
                            description: $desc,
                            attributes: $attributes,
                            conditionState: $condition ?? 'Occasion',
                            imageUrls: $this->extractImages($listing),
                            isSoldOrUnavailable: $isSold,
                        );
                    }
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->logger->debug('Failed to fetch 2ememain ad details.', [
                'url' => $cleanUrl,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<FetchedListingDto>
     */
    public function search(string $query, ?float $maxPrice = null, ?int $limit = 25, array $options = []): array
    {
        $cleanQuery = trim($query);
        if ('' === $cleanQuery) {
            return [];
        }

        if ($this->providerHealth?->isCoolingDown($this->getName())) {
            $this->logger->info('Skipping 2ememain search for "{query}" while provider is in cooldown.', [
                'query' => $cleanQuery,
            ]);

            return [];
        }

        $opts = $this->normalizeOptions($options);
        $effectiveLimit = (null !== $limit && $limit > 0) ? $limit : null;
        $excludeSold = (bool) ($opts['exclude_sold'] ?? true);
        $privateOnly = 'private' === ($opts['owner_type'] ?? 'private');

        $normalizedSlug = (string) preg_replace('/\s+/u', ' ', mb_strtolower($cleanQuery));
        $slugQuery = str_replace('%27', "'", urlencode($normalizedSlug));
        $baseUrl = sprintf('%s/q/%s/', self::BASE_URL, $slugQuery);
        $baseParams = $this->buildQueryParams($maxPrice, $opts);
        $maxPages = $this->resolveMaxPages($effectiveLimit, self::ITEMS_PER_PAGE);

        $collected = [];
        $seenIds = [];
        $ssrSucceeded = false;
        $ssrBlocked = false;

        try {
            for ($page = 1; $page <= $maxPages; ++$page) {
                if (null !== $effectiveLimit && \count($collected) >= $effectiveLimit) {
                    break;
                }

                if ($this->providerHealth?->isCoolingDown($this->getName())) {
                    $ssrBlocked = true;
                    break;
                }

                if (null !== $this->providerHealth) {
                    $this->providerHealth->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);
                } elseif ($page > 1) {
                    usleep(250_000);
                }

                $url = $page > 1 ? sprintf('%sp/%d/', $baseUrl, $page) : $baseUrl;

                $response = $this->httpClient->request('GET', $url, [
                    'timeout' => 10.0,
                    'headers' => $this->defaultHeaders(),
                    'query' => $baseParams,
                ]);

                $statusCode = $response->getStatusCode();
                if (\in_array($statusCode, [403, 429], true)) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on 2ememain search', self::BLOCK_COOLDOWN_SECONDS);
                    break;
                }

                if (200 !== $statusCode) {
                    if (1 === $page) {
                        return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, sprintf('HTTP status %d', $statusCode));
                    }
                    break;
                }

                $html = $response->getContent(false);
                if ('' === trim($html)) {
                    if (1 === $page) {
                        return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'Empty HTML body');
                    }
                    break;
                }

                if ($this->isAntiBotChallengeHtml($html, ['__NEXT_DATA__'])) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on 2ememain search', self::BLOCK_COOLDOWN_SECONDS);
                    break;
                }

                $crawler = new Crawler($html, self::BASE_URL);
                $nextNode = $crawler->filter('script#__NEXT_DATA__');
                if (0 === $nextNode->count()) {
                    break;
                }

                try {
                    /** @var mixed $decoded */
                    $decoded = $this->decoder->decode($nextNode->text(''), 'json');
                } catch (\Throwable) {
                    break;
                }

                if (!\is_array($decoded)) {
                    break;
                }

                $listingsRaw = $decoded['props']['pageProps']['searchRequestAndResponse']['listings']
                    ?? $decoded['props']['pageProps']['listings']
                    ?? null;

                if (!\is_array($listingsRaw)) {
                    break;
                }

                $ssrSucceeded = true;
                if ([] === $listingsRaw) {
                    break;
                }

                $remaining = null !== $effectiveLimit ? ($effectiveLimit - \count($collected)) : null;
                $pageItems = $this->parseListingsArray($listingsRaw, $remaining, $seenIds, $excludeSold, $privateOnly);
                if ([] === $pageItems) {
                    break;
                }

                foreach ($pageItems as $dto) {
                    $collected[] = $dto;
                }

                if (\count($listingsRaw) < 15) {
                    break;
                }
            }

            if ([] !== $collected) {
                return $collected;
            }

            if ($ssrBlocked) {
                return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'HTTP 403/429 anti-bot cooldown triggered');
            }

            if ($ssrSucceeded) {
                return [];
            }

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No 2ememain listings parsed');
        } catch (\Throwable $e) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $opts
     *
     * @return array<string, mixed>
     */
    private function buildQueryParams(?float $maxPrice, array $opts): array
    {
        // Strict second-hand lock: only request used & refurbished conditions (never new)
        $attributesByKey = ['condition:used', 'condition:refurbished'];
        if (true === ($opts['allow_shipping'] ?? true)) {
            $attributesByKey[] = 'delivery:delivery';
        }

        $params = [
            'attributesByKey' => $attributesByKey,
        ];

        $sort = \is_string($opts['sort'] ?? null) ? $opts['sort'] : 'relevance';
        if ('newest' === $sort) {
            $params['sortBy'] = 'STANDARD';
            $params['sortOrder'] = 'DECREASING';
        } elseif ('price_asc' === $sort) {
            $params['sortBy'] = 'PRICE';
            $params['sortOrder'] = 'INCREASING';
        } else {
            $params['sortBy'] = 'SORT_INDEX';
            $params['sortOrder'] = 'DECREASING';
        }

        if (is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0) {
            $params['priceFrom'] = (string) (int) floor((float) $opts['min_price'] * 100);
        }

        if (null !== $maxPrice && $maxPrice > 0.0) {
            $params['priceTo'] = (string) (int) ceil($maxPrice * 1.5 * 100);
        }

        return $params;
    }

    /**
     * @param array<int|string, mixed> $rawListings
     * @param array<string, bool>      $seenIds
     *
     * @return list<FetchedListingDto>
     */
    private function parseListingsArray(
        array $rawListings,
        ?int $limit,
        array &$seenIds,
        bool $excludeSold,
        bool $privateOnly,
    ): array {
        $listings = [];

        foreach ($rawListings as $ad) {
            if (null !== $limit && \count($listings) >= $limit) {
                break;
            }
            if (!\is_array($ad)) {
                continue;
            }

            if ($excludeSold && (true === ($ad['reserved'] ?? false) || 'RESERVED' === strtoupper((string) ($ad['priceInfo']['priceType'] ?? '')))) {
                continue;
            }

            if ($privateOnly && true === ($ad['sellerInformation']['isVerified'] ?? false) && true === ($ad['sellerInformation']['showWebsiteUrl'] ?? false)) {
                continue;
            }

            $conditionLabel = $this->extractConditionAttribute($ad);
            if (null !== $conditionLabel && \in_array(mb_strtolower($conditionLabel), self::NEW_CONDITION_VALUES, true)) {
                continue;
            }

            $externalId = isset($ad['itemId']) && is_scalar($ad['itemId']) ? trim((string) $ad['itemId']) : '';
            $title = isset($ad['title']) && \is_string($ad['title']) ? trim($ad['title']) : '';
            if ('' === $externalId || '' === $title || isset($seenIds[$externalId])) {
                continue;
            }

            $priceCents = isset($ad['priceInfo']['priceCents']) && is_numeric($ad['priceInfo']['priceCents'])
                ? (int) $ad['priceInfo']['priceCents']
                : 0;
            $price = $priceCents > 0 ? round($priceCents / 100.0, 2) : 0.0;
            if ($price <= 0.0) {
                continue;
            }

            $vipUrl = isset($ad['vipUrl']) && \is_string($ad['vipUrl']) ? trim($ad['vipUrl']) : '';
            $url = '' !== $vipUrl
                ? (str_starts_with($vipUrl, 'http') ? $vipUrl : self::BASE_URL.'/'.ltrim($vipUrl, '/'))
                : sprintf('%s/v/%s', self::BASE_URL, $externalId);

            $description = isset($ad['description']) && \is_string($ad['description']) && '' !== trim($ad['description'])
                ? trim($ad['description'])
                : null;

            $publishedAt = new \DateTimeImmutable();
            if (isset($ad['date']) && \is_string($ad['date'])) {
                try {
                    $publishedAt = new \DateTimeImmutable($ad['date']);
                } catch (\Exception) {
                    $publishedAt = new \DateTimeImmutable();
                }
            }

            $seenIds[$externalId] = true;
            $listings[] = new FetchedListingDto(
                provider: $this->getName(),
                externalId: $externalId,
                title: $title,
                price: $price,
                url: $url,
                description: $description,
                currency: 'EUR',
                imageUrls: $this->extractImages($ad),
                conditionState: $conditionLabel ?? 'Occasion',
                publishedAt: $publishedAt,
            );
        }

        return $listings;
    }

    /**
     * @param array<string, mixed> $ad
     */
    private function extractConditionAttribute(array $ad): ?string
    {
        if (!isset($ad['attributes']) || !\is_array($ad['attributes'])) {
            return null;
        }

        foreach ($ad['attributes'] as $attr) {
            if (!\is_array($attr)) {
                continue;
            }
            $key = strtolower(trim((string) ($attr['key'] ?? '')));
            if ('condition' === $key && isset($attr['value']) && \is_string($attr['value']) && '' !== trim($attr['value'])) {
                return trim($attr['value']);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $ad
     *
     * @return list<string>
     */
    private function extractImages(array $ad): array
    {
        $images = [];

        if (isset($ad['pictures']) && \is_array($ad['pictures'])) {
            foreach ($ad['pictures'] as $pic) {
                if (!\is_array($pic)) {
                    continue;
                }
                foreach (['extraExtraLargeUrl', 'largeUrl', 'mediumUrl'] as $k) {
                    if (isset($pic[$k]) && \is_string($pic[$k]) && '' !== trim($pic[$k])) {
                        $images[] = trim($pic[$k]);
                        break;
                    }
                }
            }
        }

        if ([] === $images && isset($ad['imageUrls']) && \is_array($ad['imageUrls'])) {
            foreach ($ad['imageUrls'] as $imgUrl) {
                if (\is_string($imgUrl) && '' !== trim($imgUrl)) {
                    $images[] = str_starts_with($imgUrl, '//') ? 'https:'.$imgUrl : trim($imgUrl);
                }
            }
        }

        return array_values(array_unique($images));
    }
}
