<?php

declare(strict_types=1);

namespace App\Service\Provider;

use App\Dto\Provider\FetchedListingDto;
use App\Dto\Provider\ListingDetailsDto;
use App\Dto\Provider\ProviderOptionDefinition;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class WallapopProvider extends AbstractHttpListingProvider
{
    private const API_SEARCH_URL = 'https://api.wallapop.com/api/v3/search';
    private const WEB_SEARCH_URL = 'https://fr.wallapop.com/search';
    private const ITEM_BASE_URL = 'https://fr.wallapop.com/item/';
    private const ITEMS_PER_PAGE = 40;
    private const MIN_REQUEST_INTERVAL_MS = 1500;
    private const BLOCK_COOLDOWN_SECONDS = 900;
    private const DEFAULT_LAT = '48.8566';
    private const DEFAULT_LNG = '2.3522';
    private const EU_HUB_LAT = '40.4168';
    private const EU_HUB_LNG = '-3.7038';

    public function __construct(
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
        MockListingProvider $mockListingProvider,
        DecoderInterface $decoder,
        private readonly FrenchGeocoderService $geocoder,
        #[Autowire(env: 'bool:LISTING_PROVIDER_FALLBACK_TO_MOCK')]
        bool $fallbackToMock = true,
        #[Autowire(env: 'int:LISTING_PROVIDER_MAX_UNLIMITED_PAGES')]
        int $maxUnlimitedPages = 15,
        ?ProviderHealthService $providerHealth = null,
    ) {
        parent::__construct(
            $httpClient,
            $logger,
            $mockListingProvider,
            $decoder,
            $fallbackToMock,
            $maxUnlimitedPages,
            $providerHealth,
        );
    }

    public function getName(): string
    {
        return 'wallapop';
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
                default: 'most_relevance',
                choices: [
                    'most_relevance' => 'Relevance (Default)',
                    'newest' => 'Newest First',
                    'price_low_to_high' => 'Price: Low to High',
                ],
            ),
            new ProviderOptionDefinition(
                name: 'shippable_only',
                label: 'Shippable Listings Only',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
                help: 'Only include listings eligible for Wallapop shipping to France.',
            ),
            new ProviderOptionDefinition(
                name: 'location',
                label: 'Location (City or Postal Code)',
                type: ProviderOptionDefinition::TYPE_TEXT,
                default: '',
                placeholder: 'e.g. Paris, Lyon, Toulouse, 33000',
                help: 'Optional French city/postcode to center search (defaults to Paris).',
            ),
            new ProviderOptionDefinition(
                name: 'radius_km',
                label: 'Search Radius (km)',
                type: ProviderOptionDefinition::TYPE_NUMBER,
                default: 200,
                placeholder: '200',
                min: 10,
                max: 500,
            ),
            new ProviderOptionDefinition(
                name: 'exclude_sold',
                label: 'Exclude Sold / Reserved Ads',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
                help: 'Skips items flagged as sold or reserved.',
            ),
            new ProviderOptionDefinition(
                name: 'min_price',
                label: 'Min Price (EUR)',
                type: ProviderOptionDefinition::TYPE_NUMBER,
                default: null,
                placeholder: 'Optional (skip accessories)',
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
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on Wallapop item page', self::BLOCK_COOLDOWN_SECONDS);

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
                $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge detected on Wallapop item page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            $crawler = new Crawler($html, 'https://fr.wallapop.com');
            $nextNode = $crawler->filter('script#__NEXT_DATA__');
            if ($nextNode->count() > 0) {
                try {
                    /** @var mixed $decoded */
                    $decoded = $this->decoder->decode($nextNode->text(''), 'json');
                } catch (\Throwable) {
                    $decoded = null;
                }

                if (\is_array($decoded)) {
                    $item = $decoded['props']['pageProps']['item'] ?? null;
                    if (\is_array($item)) {
                        $isSold = $this->isItemSoldOrReserved($item);
                        $desc = isset($item['description']) && \is_string($item['description']) && '' !== trim($item['description'])
                            ? trim($item['description'])
                            : null;
                        $brand = isset($item['brand']) && \is_string($item['brand']) && '' !== trim($item['brand'])
                            ? trim($item['brand'])
                            : null;
                        $condition = $this->mapCondition((string) ($item['condition'] ?? ''));

                        return new ListingDetailsDto(
                            description: $desc,
                            brand: $brand,
                            conditionState: $condition,
                            imageUrls: $this->extractImages($item),
                            isSoldOrUnavailable: $isSold,
                        );
                    }
                }
            }

            $description = null;
            $meta = $crawler->filter('meta[name="description"]');
            if ($meta->count() > 0 && '' !== trim((string) $meta->attr('content'))) {
                $description = trim((string) $meta->attr('content'));
            }

            return new ListingDetailsDto(
                description: $description,
                isSoldOrUnavailable: false !== stripos($html, '"sold":true') || false !== stripos($html, '"reserved":true'),
            );
        } catch (\Throwable $e) {
            $this->logger->debug('Failed to fetch Wallapop item details.', [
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
            $this->logger->info('Skipping Wallapop search for "{query}" while provider is in cooldown.', [
                'query' => $cleanQuery,
            ]);

            return [];
        }

        $opts = $this->normalizeOptions($options);
        $effectiveLimit = (null !== $limit && $limit > 0) ? $limit : null;
        $shippableOnly = (bool) ($opts['shippable_only'] ?? true);
        $excludeSold = (bool) ($opts['exclude_sold'] ?? true);

        $location = \is_string($opts['location'] ?? null) ? trim($opts['location']) : '';
        [$lat, $lng] = $this->resolveCoordinates($location);
        $radiusKm = is_numeric($opts['radius_km'] ?? null) ? max(10, min(500, (int) $opts['radius_km'])) : 200;

        $requestedSort = \is_string($opts['sort'] ?? null) ? $opts['sort'] : 'most_relevance';
        // Wallapop's v3 search rewrites "most_relevance" into hyper-local "closest" around Paris.
        // For nationwide/shippable searches without a specific city, use "newest" for broad catalog coverage.
        $effectiveOrderBy = ('' === $location && 'most_relevance' === $requestedSort) ? 'newest' : $requestedSort;

        $baseQuery = [
            'keywords' => $cleanQuery,
            'source' => 'search_box',
            'latitude' => $lat,
            'longitude' => $lng,
            'order_by' => $effectiveOrderBy,
        ];

        if ('' !== $location) {
            $baseQuery['distance_in_km'] = (string) $radiusKm;
        }
        if (is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0) {
            $baseQuery['min_sale_price'] = (string) (int) floor((float) $opts['min_price']);
        }
        if (null !== $maxPrice && $maxPrice > 0.0) {
            $baseQuery['max_sale_price'] = (string) (int) ceil($maxPrice * 1.5);
        }

        try {
            $apiSucceeded = false;
            $blocked = false;
            $listings = $this->searchViaApi($baseQuery, $effectiveLimit, $shippableOnly, $excludeSold, $apiSucceeded, $blocked);
            if ([] !== $listings) {
                return $listings;
            }

            if ($blocked) {
                return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'HTTP 403/429 anti-bot cooldown triggered');
            }

            // Secondary EU shippable pass when French-only inventory returns 0 hits and no local city is locked
            if ($shippableOnly && '' === $location) {
                $euQuery = array_merge($baseQuery, [
                    'latitude' => self::EU_HUB_LAT,
                    'longitude' => self::EU_HUB_LNG,
                ]);
                $euApiSucceeded = false;
                $euListings = $this->searchViaApi($euQuery, $effectiveLimit, true, $excludeSold, $euApiSucceeded, $blocked, true);
                if ([] !== $euListings) {
                    return $euListings;
                }

                if ($blocked) {
                    return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'HTTP 403/429 anti-bot cooldown triggered');
                }

                $apiSucceeded = $apiSucceeded || $euApiSucceeded;
            }

            if ($apiSucceeded) {
                return [];
            }

            // Secondary SSR fallback on fr.wallapop.com/search
            $webListings = $this->searchViaWebSsr($baseQuery, $effectiveLimit, $shippableOnly, $excludeSold, $blocked);
            if ([] !== $webListings) {
                return $webListings;
            }

            if ($blocked) {
                return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'HTTP 403/429 anti-bot cooldown triggered on SSR');
            }

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No Wallapop items parsed');
        } catch (\Throwable $e) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, $e->getMessage());
        }
    }

    /**
     * @param array<string, string> $baseQuery
     *
     * @return list<FetchedListingDto>
     */
    private function searchViaApi(
        array $baseQuery,
        ?int $limit,
        bool $shippableOnly,
        bool $excludeSold,
        bool &$apiSucceeded,
        bool &$blocked,
        bool $requireExplicitShippableFlag = false,
    ): array {
        $collected = [];
        $seenIds = [];
        $maxPages = $this->resolveMaxPages($limit, self::ITEMS_PER_PAGE);
        $maxRequests = $maxPages + 2;
        $emptySteps = 0;
        $nextPageToken = null;

        for ($request = 1; $request <= $maxRequests; ++$request) {
            if (null !== $limit && \count($collected) >= $limit) {
                break;
            }

            if ($this->providerHealth?->isCoolingDown($this->getName())) {
                $blocked = true;
                break;
            }

            if (null !== $this->providerHealth) {
                $this->providerHealth->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);
            } elseif ($request > 1) {
                usleep(250_000);
            }

            $params = (null !== $nextPageToken && '' !== $nextPageToken)
                ? ['next_page' => $nextPageToken]
                : $baseQuery;

            $response = $this->httpClient->request('GET', self::API_SEARCH_URL, [
                'timeout' => 10.0,
                'headers' => array_merge($this->defaultHeaders(), [
                    'Accept' => 'application/json, text/plain, */*',
                    'X-DeviceOS' => '0',
                    'Origin' => 'https://fr.wallapop.com',
                    'Referer' => 'https://fr.wallapop.com/',
                ]),
                'query' => $params,
            ]);

            $statusCode = $response->getStatusCode();
            if (\in_array($statusCode, [403, 429], true)) {
                $blocked = true;
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on Wallapop API', self::BLOCK_COOLDOWN_SECONDS);
                break;
            }

            if (200 !== $statusCode) {
                break;
            }

            $rawBody = $response->getContent(false);
            try {
                /** @var mixed $payload */
                $payload = $this->decoder->decode($rawBody, 'json');
            } catch (\Throwable) {
                break;
            }

            if (!\is_array($payload)) {
                break;
            }

            $items = $payload['data']['section']['payload']['items']
                ?? $payload['search_objects']
                ?? null;

            if (!\is_array($items)) {
                break;
            }

            $apiSucceeded = true;
            $nextPageToken = isset($payload['meta']['next_page']) && \is_string($payload['meta']['next_page'])
                ? trim($payload['meta']['next_page'])
                : null;

            if ([] === $items) {
                ++$emptySteps;
                if (null === $nextPageToken || '' === $nextPageToken || $emptySteps >= 2) {
                    break;
                }

                continue;
            }

            $emptySteps = 0;
            $remaining = null !== $limit ? ($limit - \count($collected)) : null;
            $parsed = $this->parseItemsArray($items, $remaining, $seenIds, $shippableOnly, $excludeSold, $requireExplicitShippableFlag);
            foreach ($parsed as $dto) {
                $collected[] = $dto;
            }

            if (null === $nextPageToken || '' === $nextPageToken) {
                break;
            }
        }

        return $collected;
    }

    /**
     * @param array<string, string> $baseQuery
     *
     * @return list<FetchedListingDto>
     */
    private function searchViaWebSsr(
        array $baseQuery,
        ?int $limit,
        bool $shippableOnly,
        bool $excludeSold,
        bool &$blocked,
    ): array {
        if ($this->providerHealth?->isCoolingDown($this->getName())) {
            $blocked = true;

            return [];
        }

        $this->providerHealth?->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);

        $response = $this->httpClient->request('GET', self::WEB_SEARCH_URL, [
            'timeout' => 10.0,
            'headers' => $this->defaultHeaders(),
            'query' => $baseQuery,
        ]);

        $statusCode = $response->getStatusCode();
        if (\in_array($statusCode, [403, 429], true)) {
            $blocked = true;
            $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on Wallapop SSR', self::BLOCK_COOLDOWN_SECONDS);

            return [];
        }

        if (200 !== $statusCode) {
            return [];
        }

        $html = $response->getContent(false);
        if ($this->isAntiBotChallengeHtml($html, ['__NEXT_DATA__'])) {
            $blocked = true;
            $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge page on Wallapop SSR', self::BLOCK_COOLDOWN_SECONDS);

            return [];
        }

        $crawler = new Crawler($html, 'https://fr.wallapop.com');
        $node = $crawler->filter('script#__NEXT_DATA__');
        if (0 === $node->count()) {
            return [];
        }

        try {
            /** @var mixed $decoded */
            $decoded = $this->decoder->decode($node->text(''), 'json');
        } catch (\Throwable) {
            return [];
        }

        if (!\is_array($decoded)) {
            return [];
        }

        $items = $decoded['props']['pageProps']['initialSearchResults']['items']
            ?? $decoded['props']['pageProps']['items']
            ?? $decoded['props']['pageProps']['searchObjects']
            ?? [];

        if (!\is_array($items) || [] === $items) {
            return [];
        }

        $seenIds = [];

        return $this->parseItemsArray($items, $limit, $seenIds, $shippableOnly, $excludeSold);
    }

    /**
     * @param array<int|string, mixed> $items
     * @param array<string, bool>      $seenIds
     *
     * @return list<FetchedListingDto>
     */
    private function parseItemsArray(
        array $items,
        ?int $limit,
        array &$seenIds,
        bool $shippableOnly,
        bool $excludeSold,
        bool $requireExplicitShippableFlag = false,
    ): array {
        $listings = [];

        foreach ($items as $item) {
            if (null !== $limit && \count($listings) >= $limit) {
                break;
            }
            if (!\is_array($item)) {
                continue;
            }

            if ($excludeSold && $this->isItemSoldOrReserved($item)) {
                continue;
            }

            if ($shippableOnly && !$this->isItemShippable($item, $requireExplicitShippableFlag)) {
                continue;
            }

            // Exclude commercial brand-new retail listings
            $rawCondition = strtolower(trim((string) ($item['condition'] ?? '')));
            $sellerType = strtolower(trim((string) ($item['user']['type'] ?? $item['seller_type'] ?? '')));
            if ('new' === $rawCondition && ('professional' === $sellerType || 'pro' === $sellerType)) {
                continue;
            }

            $externalId = isset($item['id']) && is_scalar($item['id']) ? trim((string) $item['id']) : '';
            $title = isset($item['title']) && \is_string($item['title']) ? trim($item['title']) : '';
            if ('' === $externalId || '' === $title || isset($seenIds[$externalId])) {
                continue;
            }

            $price = 0.0;
            if (isset($item['price']['amount']) && is_numeric($item['price']['amount'])) {
                $price = (float) $item['price']['amount'];
            } elseif (isset($item['price']) && is_numeric($item['price'])) {
                $price = (float) $item['price'];
            }
            if ($price <= 0.0) {
                continue;
            }

            $currency = isset($item['price']['currency']) && \is_string($item['price']['currency'])
                ? strtoupper($item['price']['currency'])
                : 'EUR';

            $webSlug = isset($item['web_slug']) && \is_string($item['web_slug']) ? trim($item['web_slug']) : '';
            $url = '' !== $webSlug ? self::ITEM_BASE_URL.ltrim($webSlug, '/') : self::ITEM_BASE_URL.$externalId;

            $description = isset($item['description']) && \is_string($item['description']) && '' !== trim($item['description'])
                ? trim($item['description'])
                : null;

            $publishedAt = new \DateTimeImmutable();
            if (isset($item['created_at']) && \is_string($item['created_at'])) {
                try {
                    $publishedAt = new \DateTimeImmutable($item['created_at']);
                } catch (\Exception) {
                    $publishedAt = new \DateTimeImmutable();
                }
            }

            $seenIds[$externalId] = true;
            $listings[] = new FetchedListingDto(
                provider: $this->getName(),
                externalId: $externalId,
                title: $title,
                price: round($price, 2),
                url: $url,
                description: $description,
                currency: $currency,
                imageUrls: $this->extractImages($item),
                conditionState: $this->mapCondition($rawCondition),
                publishedAt: $publishedAt,
            );
        }

        return $listings;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveCoordinates(string $location): array
    {
        if ('' !== $location) {
            $geo = $this->geocoder->resolve($location);
            if (null !== $geo) {
                return [$geo['lat'], $geo['lng']];
            }
        }

        return [self::DEFAULT_LAT, self::DEFAULT_LNG];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function isItemSoldOrReserved(array $item): bool
    {
        if (true === ($item['reserved']['flag'] ?? false) || true === ($item['sold']['flag'] ?? false)) {
            return true;
        }
        if (true === ($item['flags']['reserved'] ?? false) || true === ($item['flags']['sold'] ?? false)) {
            return true;
        }

        return true === ($item['is_sold'] ?? false) || true === ($item['is_reserved'] ?? false);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function isItemShippable(array $item, bool $requireExplicit = false): bool
    {
        if (isset($item['shipping']['item_is_shippable'])) {
            return (bool) $item['shipping']['item_is_shippable'];
        }
        if (isset($item['shippable'])) {
            return (bool) $item['shippable'];
        }
        if (isset($item['supports_shipping'])) {
            return (bool) $item['supports_shipping'];
        }

        return !$requireExplicit;
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return list<string>
     */
    private function extractImages(array $item): array
    {
        $images = [];
        if (isset($item['images']) && \is_array($item['images'])) {
            foreach ($item['images'] as $img) {
                if (\is_string($img) && '' !== trim($img)) {
                    $images[] = trim($img);
                } elseif (\is_array($img)) {
                    foreach (['urls', 'medium', 'big', 'original', 'small'] as $k) {
                        if (isset($img[$k]) && \is_string($img[$k]) && '' !== trim($img[$k])) {
                            $images[] = trim($img[$k]);
                            break;
                        }
                        if ('urls' === $k && isset($img['urls']['medium']) && \is_string($img['urls']['medium'])) {
                            $images[] = trim($img['urls']['medium']);
                            break;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($images));
    }

    private function mapCondition(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'un_opened' => 'Comme neuf (scellé particulier)',
            'as_good_as_new' => 'Comme neuf',
            'good' => 'Bon état',
            'fair' => 'État correct',
            'has_given_it_all' => 'Usagé',
            default => 'Occasion',
        };
    }
}
