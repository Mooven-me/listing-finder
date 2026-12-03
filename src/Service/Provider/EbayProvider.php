<?php

declare(strict_types=1);

namespace App\Service\Provider;

use App\Dto\Provider\FetchedListingDto;
use App\Dto\Provider\ListingDetailsDto;
use App\Dto\Provider\ProviderOptionDefinition;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class EbayProvider extends AbstractHttpListingProvider
{
    private const BASE_WEB_URL = 'https://www.ebay.fr';
    private const DEFAULT_API_BASE_URL = 'https://api.ebay.com';
    private const DEFAULT_MARKETPLACE_ID = 'EBAY_FR';
    private const OAUTH_TOKEN_PATH = '/identity/v1/oauth2/token';
    private const OAUTH_SCOPE = 'https://api.ebay.com/oauth/api_scope';
    private const SEARCH_PATH = '/buy/browse/v1/item_summary/search';
    private const ITEM_BY_LEGACY_ID_PATH = '/buy/browse/v1/item/get_item_by_legacy_id';
    private const ITEM_PATH = '/buy/browse/v1/item/';
    private const ITEMS_PER_PAGE = 50;
    private const MAX_OFFSET_RESULT_WINDOW = 10000;
    private const MIN_REQUEST_INTERVAL_MS = 250;
    private const BLOCK_COOLDOWN_SECONDS = 900;

    /**
     * eBay numeric conditionIds strictly restricted to pre-owned / refurbished items.
     * NEVER includes 1000 (New), 1500 (New Other / Open Box), or 1750 (New with defects).
     */
    private const CONDITION_ALL_SECOND_HAND = '2000|2010|2020|2030|2500|2750|3000|4000|5000|6000';
    private const CONDITION_USED_ONLY = '2750|3000|4000|5000|6000';
    private const CONDITION_REFURBISHED_ONLY = '2000|2010|2020|2030|2500';
    private const CONDITION_FOR_PARTS = '7000';

    /** @var list<string> */
    private const FORBIDDEN_NEW_CONDITION_IDS = ['1000', '1500', '1750'];

    /** @var list<int> */
    private const NOT_FOUND_ERROR_IDS = [11001, 11004, 11006];

    private ?string $inMemoryToken = null;
    private int $inMemoryTokenExpiresAt = 0;

    public function __construct(
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
        MockListingProvider $mockListingProvider,
        DecoderInterface $decoder,
        private readonly CacheInterface $cache,
        #[Autowire(env: 'EBAY_CLIENT_ID')]
        private readonly string $clientId = '',
        #[Autowire(env: 'EBAY_CLIENT_SECRET')]
        private readonly string $clientSecret = '',
        #[Autowire(env: 'EBAY_API_BASE_URL')]
        private readonly string $apiBaseUrl = self::DEFAULT_API_BASE_URL,
        #[Autowire(env: 'EBAY_MARKETPLACE_ID')]
        private readonly string $marketplaceId = self::DEFAULT_MARKETPLACE_ID,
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
        return 'ebay';
    }

    public function isConfigured(): bool
    {
        return '' !== trim($this->clientId) && '' !== trim($this->clientSecret);
    }

    public function requiresDetailEnrichment(string $currentDescription): bool
    {
        $trimmed = trim($currentDescription);

        return '' === $trimmed || (!str_contains($trimmed, "\n") && !str_contains($trimmed, '[Listing details checked'));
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
                    'relevance' => 'Best Match (Default)',
                    'newest' => 'Newly Listed',
                    'price_asc' => 'Price + Shipping: Lowest First',
                ],
            ),
            new ProviderOptionDefinition(
                name: 'listing_format',
                label: 'Listing Format',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'buy_it_now',
                choices: [
                    'buy_it_now' => 'Buy It Now Fixed Price (Default)',
                    'all' => 'Buy It Now + Auctions',
                ],
                help: 'Fixed-price avoids 1 EUR active auction bids skewing target-price scoring.',
            ),
            new ProviderOptionDefinition(
                name: 'condition_scope',
                label: 'Second-Hand Condition Lock',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'all_second_hand',
                choices: [
                    'all_second_hand' => 'Used & Refurbished (Default)',
                    'used_only' => 'Used (Occasion) Only',
                    'refurbished_only' => 'Certified / Seller Refurbished Only',
                ],
                help: 'Brand-new (Neuf) retail listings are always excluded.',
            ),
            new ProviderOptionDefinition(
                name: 'include_for_parts',
                label: 'Include For Parts / Not Working',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: false,
                help: 'Also include defective / for-parts listings (eBay condition 7000).',
            ),
            new ProviderOptionDefinition(
                name: 'location_scope',
                label: 'Item Location',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'eu',
                choices: [
                    'eu' => 'European Union (Default)',
                    'france' => 'France Only',
                    'worldwide' => 'Worldwide',
                ],
            ),
            new ProviderOptionDefinition(
                name: 'exclude_sold',
                label: 'Exclude Ended / Sold Listings',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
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

        if (!$this->isConfigured()) {
            return null;
        }

        if ($this->providerHealth?->isCoolingDown($this->getName())) {
            return new ListingDetailsDto(rateLimited: true);
        }

        $target = $this->resolveItemApiTarget($cleanUrl);
        if (null === $target) {
            return null;
        }

        $token = $this->getAccessToken();
        if (null === $token) {
            return null;
        }

        try {
            $retriedAuth = false;

            while (true) {
                $this->providerHealth?->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);

                $options = [
                    'timeout' => 10.0,
                    'headers' => $this->browseApiHeaders($token),
                ];
                if ([] !== $target['query']) {
                    $options['query'] = $target['query'];
                }

                $response = $this->httpClient->request('GET', $target['url'], $options);
                $statusCode = $response->getStatusCode();

                if (401 === $statusCode && !$retriedAuth) {
                    $retriedAuth = true;
                    $token = $this->getAccessToken(forceRefresh: true);
                    if (null === $token) {
                        return null;
                    }

                    continue;
                }

                if (\in_array($statusCode, [404, 410], true)) {
                    return new ListingDetailsDto(isSoldOrUnavailable: true);
                }

                if (400 === $statusCode) {
                    $body = $response->getContent(false);
                    if ($this->isNotFoundErrorPayload($body)) {
                        return new ListingDetailsDto(isSoldOrUnavailable: true);
                    }

                    return null;
                }

                if (\in_array($statusCode, [403, 429], true)) {
                    $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Rate-limit / forbidden response on eBay Browse item endpoint', self::BLOCK_COOLDOWN_SECONDS);

                    return new ListingDetailsDto(rateLimited: true);
                }

                if (200 !== $statusCode) {
                    return null;
                }

                $rawJson = $response->getContent(false);
                if ('' === trim($rawJson)) {
                    return null;
                }

                /** @var mixed $data */
                $data = $this->decoder->decode($rawJson, 'json');
                if (!\is_array($data)) {
                    return null;
                }

                return $this->parseItemDetailsPayload($data);
            }
        } catch (\Throwable $e) {
            $this->logger->debug('Failed to fetch eBay item details via Browse API.', [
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
            $this->logger->info('Skipping eBay search for "{query}" while provider is in cooldown.', [
                'query' => $cleanQuery,
            ]);

            return [];
        }

        $opts = $this->normalizeOptions($options);
        $effectiveLimit = (null !== $limit && $limit > 0) ? $limit : null;

        if (!$this->isConfigured()) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'Missing EBAY_CLIENT_ID or EBAY_CLIENT_SECRET for official eBay Browse API');
        }

        $token = $this->getAccessToken();
        if (null === $token) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'Unable to obtain eBay OAuth2 access token');
        }

        $minPrice = is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0
            ? (float) $opts['min_price']
            : null;
        $maxPriceCap = (null !== $maxPrice && $maxPrice > 0.0) ? round($maxPrice * 1.5, 2) : null;
        $excludeSold = (bool) ($opts['exclude_sold'] ?? true);

        $maxPages = $this->resolveMaxPages($effectiveLimit, self::ITEMS_PER_PAGE);
        $collected = [];
        $seenIds = [];
        $apiSucceeded = false;
        $apiBlocked = false;
        $retriedAuth = false;

        try {
            for ($page = 1; $page <= $maxPages; ++$page) {
                if (null !== $effectiveLimit && \count($collected) >= $effectiveLimit) {
                    break;
                }

                if ($this->providerHealth?->isCoolingDown($this->getName())) {
                    $apiBlocked = true;
                    break;
                }

                $offset = ($page - 1) * self::ITEMS_PER_PAGE;
                $pageLimit = null !== $effectiveLimit
                    ? min(self::ITEMS_PER_PAGE, max(1, $effectiveLimit - \count($collected)))
                    : self::ITEMS_PER_PAGE;

                if ($offset + $pageLimit > self::MAX_OFFSET_RESULT_WINDOW) {
                    break;
                }

                $this->providerHealth?->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);

                $queryParams = $this->buildBrowseQueryParams($cleanQuery, $maxPrice, $opts, $pageLimit, $offset);
                $response = $this->httpClient->request('GET', $this->apiUrl(self::SEARCH_PATH), [
                    'timeout' => 10.0,
                    'headers' => $this->browseApiHeaders($token),
                    'query' => $queryParams,
                ]);

                $statusCode = $response->getStatusCode();

                if (401 === $statusCode && !$retriedAuth) {
                    $retriedAuth = true;
                    $token = $this->getAccessToken(forceRefresh: true);
                    if (null === $token) {
                        break;
                    }
                    --$page;

                    continue;
                }

                if (\in_array($statusCode, [403, 429], true)) {
                    $apiBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Rate-limit / forbidden response on eBay Browse API', self::BLOCK_COOLDOWN_SECONDS);
                    break;
                }

                if (200 !== $statusCode) {
                    if (1 === $page) {
                        return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, sprintf('eBay Browse API HTTP status %d', $statusCode));
                    }
                    break;
                }

                $rawJson = $response->getContent(false);
                if ('' === trim($rawJson)) {
                    if (1 === $page) {
                        return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'Empty eBay Browse API response');
                    }
                    break;
                }

                /** @var mixed $payload */
                $payload = $this->decoder->decode($rawJson, 'json');
                if (!\is_array($payload)) {
                    if (1 === $page) {
                        return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'Invalid JSON response from eBay Browse API');
                    }
                    break;
                }

                if (isset($payload['total']) || \array_key_exists('itemSummaries', $payload)) {
                    $apiSucceeded = true;
                }

                $summaries = $payload['itemSummaries'] ?? null;
                if (!\is_array($summaries) || [] === $summaries) {
                    break;
                }

                $remaining = null !== $effectiveLimit ? ($effectiveLimit - \count($collected)) : null;
                $pageItems = $this->parseItemSummaries($summaries, $remaining, $seenIds, $minPrice, $maxPriceCap, $excludeSold);
                foreach ($pageItems as $dto) {
                    $collected[] = $dto;
                }

                $total = isset($payload['total']) && is_numeric($payload['total']) ? (int) $payload['total'] : 0;
                if ($offset + self::ITEMS_PER_PAGE >= $total) {
                    break;
                }
            }

            if ([] !== $collected) {
                return $collected;
            }

            if ($apiBlocked) {
                return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'eBay Browse API HTTP 403/429 cooldown triggered');
            }

            if ($apiSucceeded) {
                return [];
            }

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No eBay second-hand items parsed');
        } catch (\Throwable $e) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, $e->getMessage());
        }
    }

    private function getAccessToken(bool $forceRefresh = false): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $now = time();
        $cacheKey = 'ebay_oauth_token_'.sha1(rtrim(trim($this->apiBaseUrl), '/').'|'.trim($this->clientId));

        if ($forceRefresh) {
            $this->inMemoryToken = null;
            $this->inMemoryTokenExpiresAt = 0;

            try {
                $this->cache->delete($cacheKey);
            } catch (\Throwable) {
                // ignore cache deletion errors
            }
        } elseif (null !== $this->inMemoryToken && $this->inMemoryTokenExpiresAt > $now) {
            return $this->inMemoryToken;
        }

        try {
            /** @var array{token: string, expires_at: int}|string $cached */
            $cached = $this->cache->get($cacheKey, function (ItemInterface $item): array|string {
                $credentials = base64_encode(trim($this->clientId).':'.trim($this->clientSecret));

                $response = $this->httpClient->request('POST', $this->apiUrl(self::OAUTH_TOKEN_PATH), [
                    'timeout' => 10.0,
                    'headers' => [
                        'Authorization' => 'Basic '.$credentials,
                        'Content-Type' => 'application/x-www-form-urlencoded',
                        'Accept' => 'application/json',
                    ],
                    'body' => http_build_query([
                        'grant_type' => 'client_credentials',
                        'scope' => self::OAUTH_SCOPE,
                    ], '', '&', \PHP_QUERY_RFC3986),
                ]);

                $statusCode = $response->getStatusCode();
                if (\in_array($statusCode, [400, 401, 403, 429], true)) {
                    $this->providerHealth?->markBlocked(
                        $this->getName(),
                        $statusCode,
                        sprintf('eBay OAuth authentication/rate-limit error (HTTP %d)', $statusCode),
                        self::BLOCK_COOLDOWN_SECONDS,
                    );
                    $item->expiresAfter(1);

                    return '__ERR__';
                }

                if (200 !== $statusCode) {
                    $item->expiresAfter(1);

                    return '__ERR__';
                }

                /** @var mixed $decoded */
                $decoded = $this->decoder->decode($response->getContent(false), 'json');
                if (!\is_array($decoded) || !isset($decoded['access_token']) || !\is_string($decoded['access_token']) || '' === trim($decoded['access_token'])) {
                    $item->expiresAfter(1);

                    return '__ERR__';
                }

                $expiresIn = isset($decoded['expires_in']) && is_numeric($decoded['expires_in'])
                    ? (int) $decoded['expires_in']
                    : 7200;
                $ttl = max(60, $expiresIn - 120);
                $item->expiresAfter($ttl);

                return [
                    'token' => trim($decoded['access_token']),
                    'expires_at' => time() + $ttl,
                ];
            });

            if (\is_array($cached) && isset($cached['token']) && \is_string($cached['token']) && '' !== $cached['token']) {
                $this->inMemoryToken = $cached['token'];
                $this->inMemoryTokenExpiresAt = (int) ($cached['expires_at'] ?? ($now + 60));

                return $this->inMemoryToken;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to obtain eBay OAuth2 access token.', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $opts
     *
     * @return array<string, string>
     */
    private function buildBrowseQueryParams(string $cleanQuery, ?float $maxPrice, array $opts, int $pageLimit, int $offset): array
    {
        $conditionScope = \is_string($opts['condition_scope'] ?? null) ? $opts['condition_scope'] : 'all_second_hand';
        $conditionIds = match ($conditionScope) {
            'used_only' => self::CONDITION_USED_ONLY,
            'refurbished_only' => self::CONDITION_REFURBISHED_ONLY,
            default => self::CONDITION_ALL_SECOND_HAND,
        };
        if (true === ($opts['include_for_parts'] ?? false)) {
            $conditionIds .= '|'.self::CONDITION_FOR_PARTS;
        }

        $filters = [
            sprintf('conditionIds:{%s}', $conditionIds),
        ];

        $listingFormat = \is_string($opts['listing_format'] ?? null) ? $opts['listing_format'] : 'buy_it_now';
        if ('all' === $listingFormat) {
            $filters[] = 'buyingOptions:{FIXED_PRICE|AUCTION|BEST_OFFER}';
        } else {
            $filters[] = 'buyingOptions:{FIXED_PRICE}';
        }

        $locationScope = \is_string($opts['location_scope'] ?? null) ? $opts['location_scope'] : 'eu';
        $filters[] = match ($locationScope) {
            'france' => 'deliveryCountry:FR,itemLocationCountry:FR',
            'worldwide' => 'deliveryCountry:FR,itemLocationRegion:WORLDWIDE',
            default => 'deliveryCountry:FR,itemLocationRegion:EUROPEAN_UNION',
        };

        $minFloor = is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0
            ? (int) floor((float) $opts['min_price'])
            : null;
        $maxCap = (null !== $maxPrice && $maxPrice > 0.0)
            ? (int) ceil($maxPrice * 1.5)
            : null;

        if (null !== $minFloor && null !== $maxCap) {
            $filters[] = sprintf('price:[%d..%d],priceCurrency:EUR', $minFloor, $maxCap);
        } elseif (null !== $minFloor) {
            $filters[] = sprintf('price:[%d..],priceCurrency:EUR', $minFloor);
        } elseif (null !== $maxCap) {
            $filters[] = sprintf('price:[..%d],priceCurrency:EUR', $maxCap);
        }

        $params = [
            'q' => $cleanQuery,
            'limit' => (string) max(1, min(200, $pageLimit)),
            'filter' => implode(',', $filters),
        ];

        if ($offset > 0) {
            $params['offset'] = (string) $offset;
        }

        $sort = \is_string($opts['sort'] ?? null) ? $opts['sort'] : 'relevance';
        if ('newest' === $sort) {
            $params['sort'] = 'newlyListed';
        } elseif ('price_asc' === $sort) {
            $params['sort'] = 'price';
        }

        return $params;
    }

    /**
     * @param array<int|string, mixed> $summaries
     * @param array<string, bool>      $seenIds
     *
     * @return list<FetchedListingDto>
     */
    private function parseItemSummaries(
        array $summaries,
        ?int $limit,
        array &$seenIds,
        ?float $minPrice,
        ?float $maxPriceCap,
        bool $excludeSold,
    ): array {
        $listings = [];
        $now = new \DateTimeImmutable();

        foreach ($summaries as $item) {
            if (null !== $limit && \count($listings) >= $limit) {
                break;
            }
            if (!\is_array($item)) {
                continue;
            }

            $conditionId = isset($item['conditionId']) && is_scalar($item['conditionId'])
                ? trim((string) $item['conditionId'])
                : '';
            if ('' !== $conditionId && \in_array($conditionId, self::FORBIDDEN_NEW_CONDITION_IDS, true)) {
                continue;
            }

            $condition = isset($item['condition']) && \is_string($item['condition']) && '' !== trim($item['condition'])
                ? trim($item['condition'])
                : 'Occasion';
            if ($this->isBrandNewCondition($condition)) {
                continue;
            }

            if ($excludeSold && $this->isEndDateInPast($item['itemEndDate'] ?? null, $now)) {
                continue;
            }

            $rawItemId = isset($item['itemId']) && is_scalar($item['itemId']) ? trim((string) $item['itemId']) : '';
            $legacyId = isset($item['legacyItemId']) && is_scalar($item['legacyItemId']) ? trim((string) $item['legacyItemId']) : '';

            $externalId = $this->resolveCanonicalExternalId($rawItemId, $legacyId);
            if ('' === $externalId || isset($seenIds[$externalId])) {
                continue;
            }

            $title = isset($item['title']) && \is_string($item['title'])
                ? trim((string) preg_replace('/\s+/', ' ', $item['title']))
                : '';
            if ('' === $title) {
                continue;
            }

            $priceNode = null;
            if (isset($item['price']) && \is_array($item['price'])) {
                $priceNode = $item['price'];
            } elseif (isset($item['currentBidPrice']) && \is_array($item['currentBidPrice'])) {
                $priceNode = $item['currentBidPrice'];
            }

            $price = null !== $priceNode && isset($priceNode['value']) && is_numeric($priceNode['value'])
                ? round((float) $priceNode['value'], 2)
                : 0.0;
            if ($price <= 0.0) {
                continue;
            }
            if (null !== $minPrice && $price < $minPrice) {
                continue;
            }
            if (null !== $maxPriceCap && $price > $maxPriceCap) {
                continue;
            }

            $currency = null !== $priceNode && isset($priceNode['currency']) && \is_string($priceNode['currency']) && '' !== trim($priceNode['currency'])
                ? strtoupper(trim($priceNode['currency']))
                : 'EUR';

            $rawWebUrl = isset($item['itemWebUrl']) && \is_string($item['itemWebUrl']) ? trim($item['itemWebUrl']) : '';
            if ('' !== $rawWebUrl && str_starts_with($rawWebUrl, 'http')) {
                $url = $rawWebUrl;
            } else {
                $urlId = '' !== $legacyId ? $legacyId : $externalId;
                $url = sprintf('%s/itm/%s', self::BASE_WEB_URL, rawurlencode($urlId));
            }

            $images = $this->extractImagesFromPayload($item);

            $publishedAt = $now;
            if (isset($item['itemCreationDate']) && \is_string($item['itemCreationDate']) && '' !== trim($item['itemCreationDate'])) {
                try {
                    $publishedAt = new \DateTimeImmutable($item['itemCreationDate']);
                } catch (\Throwable) {
                    $publishedAt = $now;
                }
            }

            $snippetParts = [];
            if (isset($item['shortDescription']) && \is_string($item['shortDescription']) && '' !== trim($item['shortDescription'])) {
                $snippetParts[] = trim((string) preg_replace('/\s+/', ' ', $item['shortDescription']));
            }
            if (isset($item['conditionDescription']) && \is_string($item['conditionDescription']) && '' !== trim($item['conditionDescription'])) {
                $snippetParts[] = trim((string) preg_replace('/\s+/', ' ', $item['conditionDescription']));
            }
            $description = [] !== $snippetParts
                ? implode(' | ', $snippetParts)
                : sprintf('%s | État: %s', $title, $condition);

            $seenIds[$externalId] = true;
            $listings[] = new FetchedListingDto(
                provider: $this->getName(),
                externalId: $externalId,
                title: $title,
                price: $price,
                url: $url,
                description: $description,
                currency: $currency,
                imageUrls: $images,
                conditionState: $condition,
                publishedAt: $publishedAt,
            );
        }

        return $listings;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function parseItemDetailsPayload(array $data): ListingDetailsDto
    {
        $now = new \DateTimeImmutable();
        $isSold = $this->isEndDateInPast($data['itemEndDate'] ?? null, $now);

        if (!$isSold && isset($data['estimatedAvailabilities']) && \is_array($data['estimatedAvailabilities']) && [] !== $data['estimatedAvailabilities']) {
            $anyAvailable = false;
            foreach ($data['estimatedAvailabilities'] as $availability) {
                if (!\is_array($availability)) {
                    continue;
                }
                $status = strtoupper(trim((string) ($availability['estimatedAvailabilityStatus'] ?? '')));
                $qty = isset($availability['estimatedAvailableQuantity']) && is_numeric($availability['estimatedAvailableQuantity'])
                    ? (int) $availability['estimatedAvailableQuantity']
                    : null;

                $entryOutOfStock = 'OUT_OF_STOCK' === $status || (null !== $qty && $qty <= 0);
                if (!$entryOutOfStock) {
                    $anyAvailable = true;
                    break;
                }
            }
            if (!$anyAvailable) {
                $isSold = true;
            }
        }

        $description = null;
        if (isset($data['description']) && \is_string($data['description']) && '' !== trim($data['description'])) {
            $cleaned = $this->cleanHtmlDescription($data['description']);
            if ('' !== $cleaned) {
                $description = $cleaned;
            }
        }
        if (null === $description && isset($data['shortDescription']) && \is_string($data['shortDescription']) && '' !== trim($data['shortDescription'])) {
            $description = trim($data['shortDescription']);
        }

        $brand = isset($data['brand']) && \is_string($data['brand']) && '' !== trim($data['brand'])
            ? trim($data['brand'])
            : null;
        $categoryName = isset($data['categoryPath']) && \is_string($data['categoryPath']) && '' !== trim($data['categoryPath'])
            ? trim($data['categoryPath'])
            : null;
        $condition = isset($data['condition']) && \is_string($data['condition']) && '' !== trim($data['condition'])
            ? trim($data['condition'])
            : null;

        $attributes = [];
        if (isset($data['conditionDescription']) && \is_string($data['conditionDescription']) && '' !== trim($data['conditionDescription'])) {
            $attributes['État détaillé'] = trim((string) preg_replace('/\s+/', ' ', $data['conditionDescription']));
        }

        if (isset($data['localizedAspects']) && \is_array($data['localizedAspects'])) {
            foreach ($data['localizedAspects'] as $aspect) {
                if (!\is_array($aspect)) {
                    continue;
                }
                $name = isset($aspect['name']) && \is_string($aspect['name']) ? trim($aspect['name']) : '';
                $value = isset($aspect['value']) && is_scalar($aspect['value']) ? trim((string) $aspect['value']) : '';
                if ('' === $name || '' === $value) {
                    continue;
                }
                $attributes[$name] = $value;
                $lowerName = mb_strtolower($name);
                if (null === $brand && ('marque' === $lowerName || 'brand' === $lowerName)) {
                    $brand = $value;
                }
            }
        }

        return new ListingDetailsDto(
            description: $description,
            categoryName: $categoryName,
            brand: $brand,
            attributes: $attributes,
            conditionState: $condition,
            imageUrls: $this->extractImagesFromPayload($data),
            isSoldOrUnavailable: $isSold,
        );
    }

    /**
     * @return array{url: string, query: array<string, string>}|null
     */
    private function resolveItemApiTarget(string $url): ?array
    {
        if (1 === preg_match('~/itm/(?:[^/?#]+/)?(\d{8,15})~', $url, $idMatch)) {
            $query = ['legacy_item_id' => $idMatch[1]];
            $urlQuery = (string) parse_url($url, \PHP_URL_QUERY);
            if ('' !== $urlQuery) {
                parse_str($urlQuery, $parsedQuery);
                if (isset($parsedQuery['var']) && is_scalar($parsedQuery['var']) && '' !== trim((string) $parsedQuery['var'])) {
                    $query['legacy_variation_id'] = trim((string) $parsedQuery['var']);
                }
            }

            return [
                'url' => $this->apiUrl(self::ITEM_BY_LEGACY_ID_PATH),
                'query' => $query,
            ];
        }

        if (1 === preg_match('~(v1\|\d+\|\d+)~', $url, $restMatch)) {
            return [
                'url' => $this->apiUrl(self::ITEM_PATH.rawurlencode($restMatch[1])),
                'query' => [],
            ];
        }

        return null;
    }

    private function resolveCanonicalExternalId(string $rawItemId, string $legacyId): string
    {
        if ('' !== $rawItemId) {
            if (1 === preg_match('/^v1\|(\d+)\|0$/', $rawItemId, $m)) {
                return $m[1];
            }

            return $rawItemId;
        }

        return $legacyId;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function extractImagesFromPayload(array $payload): array
    {
        $images = [];

        if (isset($payload['image']['imageUrl']) && \is_string($payload['image']['imageUrl']) && '' !== trim($payload['image']['imageUrl'])) {
            $images[] = trim($payload['image']['imageUrl']);
        }

        if (isset($payload['additionalImages']) && \is_array($payload['additionalImages'])) {
            foreach ($payload['additionalImages'] as $img) {
                if (\is_array($img) && isset($img['imageUrl']) && \is_string($img['imageUrl']) && '' !== trim($img['imageUrl'])) {
                    $images[] = trim($img['imageUrl']);
                }
            }
        }

        if ([] === $images && isset($payload['thumbnailImages']) && \is_array($payload['thumbnailImages'])) {
            foreach ($payload['thumbnailImages'] as $img) {
                if (\is_array($img) && isset($img['imageUrl']) && \is_string($img['imageUrl']) && '' !== trim($img['imageUrl'])) {
                    $images[] = trim($img['imageUrl']);
                }
            }
        }

        return array_values(array_unique($images));
    }

    private function cleanHtmlDescription(string $rawHtml): string
    {
        $withBreaks = (string) preg_replace('/<\s*(?:br\s*\/?|\/p|\/div|\/li|\/tr|\/h[1-6])\s*>/iu', "\n", $rawHtml);
        $stripped = strip_tags($withBreaks);
        $decoded = html_entity_decode($stripped, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $lines = array_map(
            static fn (string $line): string => trim((string) preg_replace('/[ \t\r]+/', ' ', $line)),
            explode("\n", $decoded),
        );
        $nonEmpty = array_values(array_filter($lines, static fn (string $line): bool => '' !== $line));
        $result = implode("\n", $nonEmpty);

        return mb_strlen($result) > 4000 ? mb_substr($result, 0, 4000) : $result;
    }

    private function isEndDateInPast(mixed $itemEndDate, \DateTimeImmutable $now): bool
    {
        if (!\is_string($itemEndDate) || '' === trim($itemEndDate)) {
            return false;
        }

        try {
            return new \DateTimeImmutable($itemEndDate) <= $now;
        } catch (\Throwable) {
            return false;
        }
    }

    private function isNotFoundErrorPayload(string $body): bool
    {
        if ('' === trim($body)) {
            return false;
        }

        try {
            /** @var mixed $decoded */
            $decoded = $this->decoder->decode($body, 'json');
        } catch (\Throwable) {
            return false;
        }

        if (!\is_array($decoded) || !isset($decoded['errors']) || !\is_array($decoded['errors'])) {
            return false;
        }

        foreach ($decoded['errors'] as $error) {
            if (\is_array($error) && isset($error['errorId']) && is_numeric($error['errorId'])) {
                if (\in_array((int) $error['errorId'], self::NOT_FOUND_ERROR_IDS, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function browseApiHeaders(string $accessToken): array
    {
        $marketplace = trim($this->marketplaceId);

        return [
            'Authorization' => 'Bearer '.$accessToken,
            'X-EBAY-C-MARKETPLACE-ID' => '' !== $marketplace ? $marketplace : self::DEFAULT_MARKETPLACE_ID,
            'Accept' => 'application/json',
            'Accept-Language' => 'fr-FR',
        ];
    }

    private function apiUrl(string $path): string
    {
        $base = rtrim(trim($this->apiBaseUrl), '/');

        return ('' !== $base ? $base : self::DEFAULT_API_BASE_URL).$path;
    }

    private function isBrandNewCondition(string $condition): bool
    {
        $clean = trim(mb_strtolower($condition));
        if ('' === $clean) {
            return false;
        }

        if (str_contains($clean, 'occasion') || str_contains($clean, 'reconditionn') || str_contains($clean, 'comme neuf') || str_contains($clean, 'used') || str_contains($clean, 'refurbished')) {
            return false;
        }

        return 1 === preg_match('/^(?:neuf|neuf\s*\(autre\)|tout\s+neuf|brand\s*new|new(?:\s+other|\s+with\s+defects)?|neu)(?:\b|$)/iu', $clean);
    }
}
