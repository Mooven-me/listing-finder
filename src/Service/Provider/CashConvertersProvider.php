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
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class CashConvertersProvider extends AbstractHttpListingProvider
{
    private const BASE_URL = 'https://www.cashconverters.fr';
    private const SEARCH_PATH = '/p/search';
    private const ALGOLIA_CACHE_KEY = 'cashconverters_algolia_config_v2';
    private const ITEMS_PER_PAGE = 30;
    private const MIN_REQUEST_INTERVAL_MS = 1500;
    private const BLOCK_COOLDOWN_SECONDS = 900;

    public function __construct(
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
        MockListingProvider $mockListingProvider,
        DecoderInterface $decoder,
        private readonly CacheInterface $cache,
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
        return 'cashconverters';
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
                    'price_asc' => 'Price: Low to High',
                    'newest' => 'Newest First',
                ],
            ),
            new ProviderOptionDefinition(
                name: 'min_condition',
                label: 'Minimum Tested Condition',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'all',
                choices: [
                    'all' => 'All Tested Pre-Owned Conditions',
                    'very_good_plus' => 'Très bon état / Parfait état',
                    'good_plus' => 'Bon état or Better',
                ],
                help: 'Cash Converters exclusively sells store-tested second-hand items.',
            ),
            new ProviderOptionDefinition(
                name: 'exclude_sold',
                label: 'Exclude Out-of-Stock Items',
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
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on Cash Converters product page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            if (200 !== $statusCode) {
                return null;
            }

            $html = $response->getContent(false);
            if ('' === trim($html)) {
                return null;
            }

            if ($this->isAntiBotChallengeHtml($html, ['application/ld+json', 'cashconverters'])) {
                $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on Cash Converters product page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            $crawler = new Crawler($html, self::BASE_URL);
            $description = null;
            $brand = null;
            $condition = 'Occasion testée';
            $images = [];
            $attributes = [];
            $isSold = false;

            $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$description, &$brand, &$images, &$attributes, &$isSold): void {
                try {
                    /** @var mixed $decoded */
                    $decoded = $this->decoder->decode($node->text(''), 'json');
                } catch (\Throwable) {
                    return;
                }
                if (!\is_array($decoded) || 'Product' !== ($decoded['@type'] ?? null)) {
                    return;
                }

                if (isset($decoded['description']) && \is_string($decoded['description']) && '' !== trim($decoded['description'])) {
                    $description = trim($decoded['description']);
                }
                if (isset($decoded['brand']['name']) && \is_string($decoded['brand']['name'])) {
                    $brand = trim($decoded['brand']['name']);
                } elseif (isset($decoded['brand']) && \is_string($decoded['brand'])) {
                    $brand = trim($decoded['brand']);
                }
                if (isset($decoded['sku']) && is_scalar($decoded['sku'])) {
                    $attributes['SKU'] = trim((string) $decoded['sku']);
                }
                if (isset($decoded['image']) && \is_string($decoded['image'])) {
                    $images[] = $decoded['image'];
                } elseif (isset($decoded['image']) && \is_array($decoded['image'])) {
                    foreach ($decoded['image'] as $img) {
                        if (\is_string($img) && '' !== trim($img)) {
                            $images[] = trim($img);
                        }
                    }
                }
                $avail = strtolower((string) ($decoded['offers']['availability'] ?? ''));
                if (str_contains($avail, 'outofstock') || str_contains($avail, 'soldout')) {
                    $isSold = true;
                }
            });

            if (null === $description) {
                $meta = $crawler->filter('meta[name="description"]');
                if ($meta->count() > 0 && '' !== trim((string) $meta->attr('content'))) {
                    $description = trim((string) $meta->attr('content'));
                }
            }

            return new ListingDetailsDto(
                description: $description,
                brand: $brand,
                attributes: $attributes,
                conditionState: $condition,
                imageUrls: array_values(array_unique($images)),
                isSoldOrUnavailable: $isSold,
            );
        } catch (\Throwable $e) {
            $this->logger->debug('Failed to fetch Cash Converters product details.', [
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
            $this->logger->info('Skipping Cash Converters search for "{query}" while provider is in cooldown.', [
                'query' => $cleanQuery,
            ]);

            return [];
        }

        $opts = $this->normalizeOptions($options);
        $effectiveLimit = (null !== $limit && $limit > 0) ? $limit : null;
        $minPrice = is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0 ? (float) $opts['min_price'] : null;
        $maxPriceCap = (null !== $maxPrice && $maxPrice > 0.0) ? round($maxPrice * 1.5, 2) : null;
        $excludeSold = (bool) ($opts['exclude_sold'] ?? true);
        $minCondition = \is_string($opts['min_condition'] ?? null) ? $opts['min_condition'] : 'all';

        try {
            $blocked = false;
            $algoliaConfig = $this->discoverAlgoliaConfig($blocked);
            if ($blocked) {
                return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'HTTP 403/429 anti-bot cooldown triggered');
            }

            if (null !== $algoliaConfig) {
                $algoliaSucceeded = false;
                $algoliaResults = $this->searchViaAlgolia(
                    $algoliaConfig,
                    $cleanQuery,
                    $effectiveLimit,
                    $minPrice,
                    $maxPriceCap,
                    $excludeSold,
                    $minCondition,
                    $algoliaSucceeded,
                    $blocked,
                );
                if ([] !== $algoliaResults) {
                    return $algoliaResults;
                }
                if ($blocked) {
                    return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'HTTP 403/429 on Algolia query');
                }
                if ($algoliaSucceeded) {
                    return [];
                }
            }

            // Fallback: HTML / JSON-LD search page parsing
            $ssrSucceeded = false;
            $htmlResults = $this->searchViaHtmlFallback(
                $cleanQuery,
                $effectiveLimit,
                $minPrice,
                $maxPriceCap,
                $excludeSold,
                $minCondition,
                $ssrSucceeded,
                $blocked,
            );
            if ([] !== $htmlResults) {
                return $htmlResults;
            }
            if ($blocked) {
                return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'HTTP 403/429 on HTML fallback');
            }
            if ($ssrSucceeded) {
                return [];
            }

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No Cash Converters items parsed');
        } catch (\Throwable $e) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, $e->getMessage());
        }
    }

    /**
     * Discovers and caches (24h) the public frontend Algolia search credentials embedded in cashconverters.fr.
     *
     * @return array{app_id: string, api_key: string, index_name: string}|null
     */
    private function discoverAlgoliaConfig(bool &$blocked): ?array
    {
        try {
            /** @var array{app_id: string, api_key: string, index_name: string}|string $cached */
            $cached = $this->cache->get(self::ALGOLIA_CACHE_KEY, function (ItemInterface $item) use (&$blocked): array|string {
                $item->expiresAfter(86400);

                $this->providerHealth?->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);
                $response = $this->httpClient->request('GET', self::BASE_URL.self::SEARCH_PATH, [
                    'timeout' => 10.0,
                    'headers' => $this->defaultHeaders(),
                ]);

                $status = $response->getStatusCode();
                if (\in_array($status, [403, 429], true)) {
                    $blocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), $status, 'Anti-bot / rate-limit on Cash Converters storefront', self::BLOCK_COOLDOWN_SECONDS);
                    $item->expiresAfter(60);

                    return '__NONE__';
                }

                if (200 !== $status) {
                    $item->expiresAfter(300);

                    return '__NONE__';
                }

                $html = $response->getContent(false);
                if ($this->isAntiBotChallengeHtml($html, ['cashconverters', 'algolia', 'application/ld+json'])) {
                    $blocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on Cash Converters storefront', self::BLOCK_COOLDOWN_SECONDS);
                    $item->expiresAfter(60);

                    return '__NONE__';
                }

                $appId = null;
                $apiKey = null;
                $indexName = null;

                if (1 === preg_match('/data-application-id=["\']([A-Z0-9]{8,16})["\']/i', $html, $m)
                    || 1 === preg_match('/["\'](?:algolia_?app_?id|applicationId|appId)["\']\s*[:=]\s*["\']([A-Z0-9]{8,16})["\']/i', $html, $m)
                ) {
                    $appId = $m[1];
                }
                if (1 === preg_match('/data-api-(?:admin-)?key=["\']([a-f0-9]{20,64})["\']/i', $html, $m)
                    || 1 === preg_match('/["\'](?:algolia_?api_?key|searchApiKey|apiKey)["\']\s*[:=]\s*["\']([a-f0-9]{20,64})["\']/i', $html, $m)
                ) {
                    $apiKey = $m[1];
                }
                if (1 === preg_match('/data-index-name=["\']([a-zA-Z0-9_.-]{3,80})["\']/i', $html, $m)
                    || 1 === preg_match('/["\'](?:algolia_?index_?name|indexName|productsIndex)["\']\s*[:=]\s*["\']([a-zA-Z0-9_.-]{3,80})["\']/i', $html, $m)
                ) {
                    $indexName = $m[1];
                }

                if (null !== $appId && null !== $apiKey && null !== $indexName) {
                    return [
                        'app_id' => $appId,
                        'api_key' => $apiKey,
                        'index_name' => $indexName,
                    ];
                }

                $item->expiresAfter(3600);

                return '__NONE__';
            });

            return \is_array($cached) ? $cached : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array{app_id: string, api_key: string, index_name: string} $config
     *
     * @return list<FetchedListingDto>
     */
    private function searchViaAlgolia(
        array $config,
        string $cleanQuery,
        ?int $limit,
        ?float $minPrice,
        ?float $maxPriceCap,
        bool $excludeSold,
        string $minCondition,
        bool &$succeeded,
        bool &$blocked,
    ): array {
        $collected = [];
        $seenIds = [];
        $maxPages = $this->resolveMaxPages($limit, self::ITEMS_PER_PAGE);
        $endpoint = sprintf('https://%s-dsn.algolia.net/1/indexes/%s/query', strtolower($config['app_id']), rawurlencode($config['index_name']));

        $numericFilters = [];
        if (null !== $minPrice) {
            $numericFilters[] = sprintf('price>=%s', $minPrice);
        }
        if (null !== $maxPriceCap) {
            $numericFilters[] = sprintf('price<=%s', $maxPriceCap);
        }

        for ($page = 0; $page < $maxPages; ++$page) {
            if (null !== $limit && \count($collected) >= $limit) {
                break;
            }

            if ($this->providerHealth?->isCoolingDown($this->getName())) {
                $blocked = true;
                break;
            }

            $this->providerHealth?->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);

            $body = [
                'query' => $cleanQuery,
                'hitsPerPage' => self::ITEMS_PER_PAGE,
                'page' => $page,
            ];
            if ([] !== $numericFilters) {
                $body['numericFilters'] = $numericFilters;
            }

            $response = $this->httpClient->request('POST', $endpoint, [
                'timeout' => 10.0,
                'headers' => [
                    'X-Algolia-Application-Id' => $config['app_id'],
                    'X-Algolia-API-Key' => $config['api_key'],
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'json' => $body,
            ]);

            $status = $response->getStatusCode();
            if (\in_array($status, [403, 429], true)) {
                $blocked = true;
                $this->providerHealth?->markBlocked($this->getName(), $status, 'Rate-limit / forbidden response on Cash Converters Algolia', self::BLOCK_COOLDOWN_SECONDS);
                break;
            }

            if (200 !== $status) {
                break;
            }

            try {
                /** @var mixed $payload */
                $payload = $this->decoder->decode($response->getContent(false), 'json');
            } catch (\Throwable) {
                break;
            }

            if (!\is_array($payload) || !isset($payload['hits']) || !\is_array($payload['hits'])) {
                break;
            }

            $succeeded = true;
            $hits = $payload['hits'];
            if ([] === $hits) {
                break;
            }

            foreach ($hits as $hit) {
                if (null !== $limit && \count($collected) >= $limit) {
                    break;
                }
                if (!\is_array($hit)) {
                    continue;
                }

                if ($excludeSold && (
                    false === ($hit['in_stock'] ?? true)
                    || (isset($hit['stock']) && is_numeric($hit['stock']) && (int) $hit['stock'] <= 0)
                    || (isset($hit['nbOffer']) && is_numeric($hit['nbOffer']) && (int) $hit['nbOffer'] <= 0)
                )) {
                    continue;
                }

                $externalId = isset($hit['objectID']) && is_scalar($hit['objectID']) ? trim((string) $hit['objectID']) : '';
                $title = '';
                foreach (['name', 'title', 'label'] as $titleKey) {
                    if (isset($hit[$titleKey]) && \is_string($hit[$titleKey]) && '' !== trim($hit[$titleKey])) {
                        $title = trim($hit[$titleKey]);
                        break;
                    }
                }
                $price = isset($hit['price']) && is_numeric($hit['price']) ? round((float) $hit['price'], 2) : 0.0;

                if ('' === $externalId || '' === $title || $price <= 0.0 || isset($seenIds[$externalId])) {
                    continue;
                }
                if (null !== $minPrice && $price < $minPrice) {
                    continue;
                }
                if (null !== $maxPriceCap && $price > $maxPriceCap) {
                    continue;
                }

                $condition = isset($hit['condition']) && \is_string($hit['condition']) && '' !== trim($hit['condition'])
                    ? trim($hit['condition'])
                    : (isset($hit['state']) && \is_string($hit['state']) && '' !== trim($hit['state']) ? trim($hit['state']) : 'Occasion testée');

                if (!$this->matchesCondition($condition, $minCondition)) {
                    continue;
                }

                $rawUrl = isset($hit['url']) && \is_string($hit['url']) ? trim($hit['url']) : '';
                $slug = isset($hit['slug']) && \is_string($hit['slug']) ? trim($hit['slug']) : '';
                if ('' !== $rawUrl) {
                    $url = str_starts_with($rawUrl, 'http') ? $rawUrl : self::BASE_URL.'/'.ltrim($rawUrl, '/');
                } elseif ('' !== $slug) {
                    $url = sprintf('%s/product/%s', self::BASE_URL, ltrim($slug, '/'));
                } else {
                    $url = sprintf('%s/product/%s', self::BASE_URL, rawurlencode($externalId));
                }

                $images = [];
                foreach (['image_url', 'image', 'image1', 'image2', 'thumbnail'] as $imgKey) {
                    if (isset($hit[$imgKey]) && \is_string($hit[$imgKey]) && '' !== trim($hit[$imgKey])) {
                        $images[] = trim($hit[$imgKey]);
                    }
                }
                $images = array_values(array_unique($images));

                $seenIds[$externalId] = true;
                $collected[] = new FetchedListingDto(
                    provider: $this->getName(),
                    externalId: $externalId,
                    title: $title,
                    price: $price,
                    url: $url,
                    description: isset($hit['description']) && \is_string($hit['description']) && '' !== trim($hit['description']) ? trim($hit['description']) : null,
                    currency: 'EUR',
                    imageUrls: $images,
                    conditionState: $condition,
                    publishedAt: new \DateTimeImmutable(),
                );
            }

            $nbPages = isset($payload['nbPages']) && is_numeric($payload['nbPages']) ? (int) $payload['nbPages'] : 1;
            if ($page + 1 >= $nbPages) {
                break;
            }
        }

        return $collected;
    }

    /**
     * @return list<FetchedListingDto>
     */
    private function searchViaHtmlFallback(
        string $cleanQuery,
        ?int $limit,
        ?float $minPrice,
        ?float $maxPriceCap,
        bool $excludeSold,
        string $minCondition,
        bool &$succeeded,
        bool &$blocked,
    ): array {
        if ($this->providerHealth?->isCoolingDown($this->getName())) {
            $blocked = true;

            return [];
        }

        $this->providerHealth?->throttle($this->getName(), self::MIN_REQUEST_INTERVAL_MS);

        $response = $this->httpClient->request('GET', self::BASE_URL.self::SEARCH_PATH, [
            'timeout' => 10.0,
            'headers' => $this->defaultHeaders(),
            'query' => ['q' => $cleanQuery],
        ]);

        $status = $response->getStatusCode();
        if (\in_array($status, [403, 429], true)) {
            $blocked = true;
            $this->providerHealth?->markBlocked($this->getName(), $status, 'Anti-bot / rate-limit on Cash Converters HTML search', self::BLOCK_COOLDOWN_SECONDS);

            return [];
        }

        if (200 !== $status) {
            return [];
        }

        $html = $response->getContent(false);
        if ($this->isAntiBotChallengeHtml($html, ['application/ld+json', 'product', 'cashconverters'])) {
            $blocked = true;
            $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on Cash Converters HTML search', self::BLOCK_COOLDOWN_SECONDS);

            return [];
        }

        if (str_contains($html, '<body')) {
            $succeeded = true;
        }

        $crawler = new Crawler($html, self::BASE_URL);
        $listings = [];
        $seenIds = [];

        $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$listings, &$seenIds, $limit, $minPrice, $maxPriceCap, $excludeSold, $minCondition): void {
            if (null !== $limit && \count($listings) >= $limit) {
                return;
            }
            try {
                /** @var mixed $decoded */
                $decoded = $this->decoder->decode($node->text(''), 'json');
            } catch (\Throwable) {
                return;
            }
            if (!\is_array($decoded)) {
                return;
            }

            $elements = [];
            if ('ItemList' === ($decoded['@type'] ?? null) && isset($decoded['itemListElement']) && \is_array($decoded['itemListElement'])) {
                foreach ($decoded['itemListElement'] as $el) {
                    if (\is_array($el)) {
                        $elements[] = isset($el['item']) && \is_array($el['item']) ? $el['item'] : $el;
                    }
                }
            } elseif ('Product' === ($decoded['@type'] ?? null)) {
                $elements[] = $decoded;
            }

            foreach ($elements as $prod) {
                if (null !== $limit && \count($listings) >= $limit) {
                    break;
                }
                $title = isset($prod['name']) && \is_string($prod['name']) ? trim($prod['name']) : '';
                $rawUrl = isset($prod['url']) && \is_string($prod['url']) ? trim($prod['url']) : '';
                $price = isset($prod['offers']['price']) ? $this->parseEuroPrice((string) $prod['offers']['price']) : 0.0;
                $avail = strtolower((string) ($prod['offers']['availability'] ?? ''));

                if ('' === $title || '' === $rawUrl || $price <= 0.0) {
                    continue;
                }
                if ($excludeSold && (str_contains($avail, 'outofstock') || str_contains($avail, 'soldout'))) {
                    continue;
                }
                if (null !== $minPrice && $price < $minPrice) {
                    continue;
                }
                if (null !== $maxPriceCap && $price > $maxPriceCap) {
                    continue;
                }

                $condition = 'Occasion testée';
                if (!$this->matchesCondition($condition, $minCondition)) {
                    continue;
                }

                $url = str_starts_with($rawUrl, 'http') ? $rawUrl : self::BASE_URL.'/'.ltrim($rawUrl, '/');
                $externalId = isset($prod['sku']) && is_scalar($prod['sku']) ? trim((string) $prod['sku']) : sha1(strtolower((string) parse_url($url, \PHP_URL_PATH)));
                if (isset($seenIds[$externalId])) {
                    continue;
                }

                $seenIds[$externalId] = true;
                $listings[] = new FetchedListingDto(
                    provider: $this->getName(),
                    externalId: $externalId,
                    title: $title,
                    price: $price,
                    url: $url,
                    description: isset($prod['description']) && \is_string($prod['description']) ? trim($prod['description']) : null,
                    currency: 'EUR',
                    imageUrls: isset($prod['image']) && \is_string($prod['image']) ? [$prod['image']] : [],
                    conditionState: $condition,
                    publishedAt: new \DateTimeImmutable(),
                );
            }
        });

        return $listings;
    }

    private function matchesCondition(string $condition, string $minCondition): bool
    {
        if ('all' === $minCondition) {
            return true;
        }
        $lower = mb_strtolower($condition);
        if ('very_good_plus' === $minCondition) {
            return str_contains($lower, 'parfait') || str_contains($lower, 'comme neuf') || str_contains($lower, 'très bon') || str_contains($lower, 'tres bon');
        }
        if ('good_plus' === $minCondition) {
            return !str_contains($lower, 'correct') && !str_contains($lower, 'usagé') && !str_contains($lower, 'usage');
        }

        return true;
    }
}
