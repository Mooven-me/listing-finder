<?php

declare(strict_types=1);

namespace App\Service\Provider;

use App\Dto\Provider\FetchedListingDto;
use App\Dto\Provider\ListingDetailsDto;
use App\Dto\Provider\ProviderOptionDefinition;
use Symfony\Component\DomCrawler\Crawler;

class BackMarketProvider extends AbstractHttpListingProvider
{
    private const BASE_URL = 'https://www.backmarket.fr';
    private const SEARCH_URL = 'https://www.backmarket.fr/fr-fr/search';
    private const ITEMS_PER_PAGE = 30;
    private const MIN_REQUEST_INTERVAL_MS = 2000;
    private const BLOCK_COOLDOWN_SECONDS = 900;

    public function getName(): string
    {
        return 'backmarket';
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
                    'price_desc' => 'Price: High to Low',
                ],
                help: 'Matches BackMarket refurbished search ranking by default.',
            ),
            new ProviderOptionDefinition(
                name: 'grade',
                label: 'Refurbished Cosmetic Grade',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'all',
                choices: [
                    'all' => 'All Refurbished Grades',
                    'mint' => 'Parfait état (Mint) Only',
                    'good_plus' => 'Très bon état or Better',
                ],
                help: 'BackMarket exclusively lists refurbished / second-hand products.',
            ),
            new ProviderOptionDefinition(
                name: 'exclude_sold',
                label: 'Exclude Out-of-Stock Offers',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
                help: 'Skips refurbished listings marked OutOfStock or SoldOut.',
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
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on BackMarket product page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            if (200 !== $statusCode) {
                return null;
            }

            $html = $response->getContent(false);
            if ('' === trim($html)) {
                return null;
            }

            if ($this->isAntiBotChallengeHtml($html, ['application/ld+json', '__NEXT_DATA__', '__NUXT', '/fr-fr/p/'])) {
                $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge detected on BackMarket product page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            $crawler = new Crawler($html, self::BASE_URL);
            $description = null;
            $brand = null;
            $category = null;
            $condition = 'Reconditionné';
            $images = [];
            $attributes = [];
            $isSold = false;

            foreach ($this->extractJsonLdObjects($crawler) as $node) {
                $type = $this->normalizeSchemaType($node['@type'] ?? null);
                if ('Product' !== $type) {
                    continue;
                }

                if (isset($node['description']) && \is_string($node['description']) && '' !== trim($node['description'])) {
                    $description = trim($node['description']);
                }

                if (isset($node['brand'])) {
                    if (\is_string($node['brand']) && '' !== trim($node['brand'])) {
                        $brand = trim($node['brand']);
                    } elseif (\is_array($node['brand']) && isset($node['brand']['name']) && \is_string($node['brand']['name'])) {
                        $brand = trim($node['brand']['name']);
                    }
                }

                if (isset($node['category']) && \is_string($node['category']) && '' !== trim($node['category'])) {
                    $category = trim($node['category']);
                }

                if (isset($node['sku']) && \is_scalar($node['sku']) && '' !== trim((string) $node['sku'])) {
                    $attributes['SKU'] = trim((string) $node['sku']);
                }

                if (isset($node['image'])) {
                    if (\is_string($node['image']) && '' !== trim($node['image'])) {
                        $images[] = trim($node['image']);
                    } elseif (\is_array($node['image'])) {
                        foreach ($node['image'] as $img) {
                            if (\is_string($img) && '' !== trim($img)) {
                                $images[] = trim($img);
                            }
                        }
                    }
                }

                $offers = $node['offers'] ?? null;
                if (\is_array($offers)) {
                    if ($this->areOffersOutOfStock($offers)) {
                        $isSold = true;
                    }
                    $parsedGrade = $this->extractGradeFromText((string) ($offers['itemCondition'] ?? ''));
                    if (null !== $parsedGrade) {
                        $condition = $parsedGrade;
                    }
                }

                break;
            }

            if (null === $description) {
                $meta = $crawler->filter('meta[name="description"]');
                if ($meta->count() > 0) {
                    $metaContent = trim((string) $meta->attr('content'));
                    if ('' !== $metaContent) {
                        $description = $metaContent;
                    }
                }
            }

            return new ListingDetailsDto(
                description: $description,
                categoryName: $category,
                brand: $brand,
                attributes: $attributes,
                conditionState: $condition,
                imageUrls: array_values(array_unique($images)),
                isSoldOrUnavailable: $isSold,
            );
        } catch (\Throwable $e) {
            $this->logger->debug('Failed to fetch BackMarket product details.', [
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
            $this->logger->info('Skipping BackMarket search for "{query}" while provider is in cooldown.', [
                'query' => $cleanQuery,
            ]);

            return [];
        }

        $opts = $this->normalizeOptions($options);
        $effectiveLimit = (null !== $limit && $limit > 0) ? $limit : null;
        $minPrice = is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0
            ? (float) $opts['min_price']
            : null;
        $maxPriceCap = (null !== $maxPrice && $maxPrice > 0.0) ? round($maxPrice * 1.5, 2) : null;
        $excludeSold = (bool) ($opts['exclude_sold'] ?? true);
        $gradeFilter = \is_string($opts['grade'] ?? null) ? $opts['grade'] : 'all';
        $sort = \is_string($opts['sort'] ?? null) ? $opts['sort'] : 'relevance';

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

                $queryParams = ['q' => $cleanQuery];
                if ($page > 1) {
                    $queryParams['page'] = (string) $page;
                }
                if ('price_asc' === $sort) {
                    $queryParams['sort'] = 'price-asc';
                } elseif ('price_desc' === $sort) {
                    $queryParams['sort'] = 'price-desc';
                }

                $response = $this->httpClient->request('GET', self::SEARCH_URL, [
                    'timeout' => 10.0,
                    'headers' => $this->defaultHeaders(),
                    'query' => $queryParams,
                ]);

                $statusCode = $response->getStatusCode();
                if (\in_array($statusCode, [403, 429], true)) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on BackMarket search', self::BLOCK_COOLDOWN_SECONDS);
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

                if ($this->isAntiBotChallengeHtml($html, ['__NEXT_DATA__', '__NUXT', 'application/ld+json', '/fr-fr/p/'])) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge page on BackMarket search', self::BLOCK_COOLDOWN_SECONDS);
                    break;
                }

                if (1 === $page && (str_contains($html, '__NEXT_DATA__') || str_contains($html, '__NUXT') || str_contains($html, 'application/ld+json') || str_contains($html, '<body'))) {
                    $ssrSucceeded = true;
                }

                $remaining = null !== $effectiveLimit ? ($effectiveLimit - \count($collected)) : null;
                $pageItems = $this->parseSearchPage($html, $remaining, $seenIds, $minPrice, $maxPriceCap, $excludeSold, $gradeFilter);
                if ([] === $pageItems) {
                    break;
                }

                foreach ($pageItems as $dto) {
                    $collected[] = $dto;
                }

                if (\count($pageItems) < 10) {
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
                $this->logger->info('Provider {provider} SSR returned 0 listings for query "{query}".', [
                    'provider' => $this->getName(),
                    'query' => $cleanQuery,
                ]);

                return [];
            }

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No BackMarket items parsed');
        } catch (\Throwable $e) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, $e->getMessage());
        }
    }

    /**
     * @param array<string, bool> $seenIds
     *
     * @return list<FetchedListingDto>
     */
    private function parseSearchPage(
        string $html,
        ?int $limit,
        array &$seenIds,
        ?float $minPrice,
        ?float $maxPriceCap,
        bool $excludeSold,
        string $gradeFilter,
    ): array {
        $crawler = new Crawler($html, self::BASE_URL);
        $listings = [];

        // Strategy 1: __NEXT_DATA__ / __NUXT_DATA__ JSON hydration payload
        foreach ($this->extractHydrationProducts($crawler) as $candidate) {
            if (null !== $limit && \count($listings) >= $limit) {
                return $listings;
            }
            $dto = $this->buildDtoFromCandidate($candidate, $seenIds, $minPrice, $maxPriceCap, $excludeSold, $gradeFilter);
            if (null !== $dto) {
                $listings[] = $dto;
            }
        }

        // Strategy 2: Schema.org JSON-LD (ItemList, @graph, Product with Offer or AggregateOffer.lowPrice)
        if ([] === $listings) {
            foreach ($this->extractJsonLdProducts($crawler) as $candidate) {
                if (null !== $limit && \count($listings) >= $limit) {
                    return $listings;
                }
                $dto = $this->buildDtoFromCandidate($candidate, $seenIds, $minPrice, $maxPriceCap, $excludeSold, $gradeFilter);
                if (null !== $dto) {
                    $listings[] = $dto;
                }
            }
        }

        // Strategy 3: Semantic HTML product cards fallback
        if ([] === $listings) {
            foreach ($this->extractHtmlCardProducts($crawler) as $candidate) {
                if (null !== $limit && \count($listings) >= $limit) {
                    return $listings;
                }
                $dto = $this->buildDtoFromCandidate($candidate, $seenIds, $minPrice, $maxPriceCap, $excludeSold, $gradeFilter);
                if (null !== $dto) {
                    $listings[] = $dto;
                }
            }
        }

        return $listings;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, bool>  $seenIds
     */
    private function buildDtoFromCandidate(
        array $candidate,
        array &$seenIds,
        ?float $minPrice,
        ?float $maxPriceCap,
        bool $excludeSold,
        string $gradeFilter,
    ): ?FetchedListingDto {
        $title = isset($candidate['title']) && \is_string($candidate['title']) ? trim((string) preg_replace('/\s+/', ' ', $candidate['title'])) : '';
        $rawUrl = isset($candidate['url']) && \is_string($candidate['url']) ? trim($candidate['url']) : '';
        $price = isset($candidate['price']) && is_numeric($candidate['price']) ? round((float) $candidate['price'], 2) : 0.0;
        $outOfStock = (bool) ($candidate['out_of_stock'] ?? false);

        if ('' === $title || '' === $rawUrl || $price <= 0.0) {
            return null;
        }

        if ($excludeSold && $outOfStock) {
            return null;
        }

        if (null !== $minPrice && $price < $minPrice) {
            return null;
        }

        if (null !== $maxPriceCap && $price > $maxPriceCap) {
            return null;
        }

        $url = str_starts_with($rawUrl, 'http') ? $rawUrl : self::BASE_URL.'/'.ltrim($rawUrl, '/');
        $externalId = $this->extractCanonicalExternalId($url, isset($candidate['id']) && is_scalar($candidate['id']) ? (string) $candidate['id'] : null);
        if ('' === $externalId || isset($seenIds[$externalId])) {
            return null;
        }

        $condition = isset($candidate['condition']) && \is_string($candidate['condition']) && '' !== trim($candidate['condition'])
            ? trim($candidate['condition'])
            : 'Reconditionné';

        if (!$this->matchesGradeFilter($condition, $gradeFilter)) {
            return null;
        }

        $images = [];
        if (isset($candidate['images']) && \is_array($candidate['images'])) {
            foreach ($candidate['images'] as $img) {
                if (\is_string($img) && '' !== trim($img)) {
                    $images[] = trim($img);
                }
            }
        }

        $description = isset($candidate['description']) && \is_string($candidate['description']) && '' !== trim($candidate['description'])
            ? trim($candidate['description'])
            : null;

        $seenIds[$externalId] = true;

        return new FetchedListingDto(
            provider: $this->getName(),
            externalId: $externalId,
            title: $title,
            price: $price,
            url: $url,
            description: $description,
            currency: 'EUR',
            imageUrls: array_values(array_unique($images)),
            conditionState: $condition,
            publishedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractHydrationProducts(Crawler $crawler): array
    {
        $products = [];

        foreach (['script#__NEXT_DATA__', 'script#__NUXT_DATA__'] as $selector) {
            $node = $crawler->filter($selector);
            if (0 === $node->count()) {
                continue;
            }

            try {
                /** @var mixed $decoded */
                $decoded = $this->decoder->decode($node->text(''), 'json');
            } catch (\Throwable) {
                continue;
            }

            if (\is_array($decoded)) {
                $this->collectHydrationProductNodes($decoded, $products, 0);
            }
        }

        return $products;
    }

    /**
     * @param array<int|string, mixed>   $data
     * @param list<array<string, mixed>> $products
     */
    private function collectHydrationProductNodes(array $data, array &$products, int $depth): void
    {
        if ($depth > 12 || \count($products) >= 120) {
            return;
        }

        $title = $data['title'] ?? $data['name'] ?? null;
        $slugOrUrl = $data['url'] ?? $data['href'] ?? $data['link'] ?? $data['slug'] ?? null;
        $rawPrice = $data['price'] ?? $data['minPrice'] ?? $data['min_price'] ?? $data['priceWithCurrency'] ?? null;

        if (\is_string($title) && '' !== trim($title) && \is_string($slugOrUrl) && '' !== trim($slugOrUrl) && null !== $rawPrice) {
            $price = $this->extractNumericPrice($rawPrice);
            $looksLikeProductUrl = str_contains($slugOrUrl, '/fr-fr/p/') || (isset($data['id']) && !str_contains($slugOrUrl, '/'));

            if ($price > 0.0 && $looksLikeProductUrl) {
                $url = str_contains($slugOrUrl, '/fr-fr/p/')
                    ? $slugOrUrl
                    : sprintf('/fr-fr/p/%s/%s', ltrim($slugOrUrl, '/'), (string) ($data['id'] ?? ''));

                $images = [];
                foreach (['image', 'imageUrl', 'thumbnail', 'mainImage', 'coverImage'] as $imgKey) {
                    if (isset($data[$imgKey]) && \is_string($data[$imgKey]) && '' !== trim($data[$imgKey])) {
                        $images[] = trim($data[$imgKey]);
                    } elseif (isset($data[$imgKey]['url']) && \is_string($data[$imgKey]['url'])) {
                        $images[] = trim($data[$imgKey]['url']);
                    }
                }

                $gradeRaw = (string) ($data['grade'] ?? $data['condition'] ?? $data['state'] ?? '');
                $products[] = [
                    'id' => isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
                    'title' => trim($title),
                    'url' => $url,
                    'price' => $price,
                    'description' => isset($data['description']) && \is_string($data['description']) ? $data['description'] : null,
                    'condition' => $this->extractGradeFromText($gradeRaw) ?? 'Reconditionné',
                    'images' => $images,
                    'out_of_stock' => (isset($data['inStock']) && false === $data['inStock'])
                        || (isset($data['isAvailable']) && false === $data['isAvailable'])
                        || (isset($data['outOfStock']) && true === $data['outOfStock']),
                ];

                return;
            }
        }

        foreach ($data as $value) {
            if (\is_array($value)) {
                $this->collectHydrationProductNodes($value, $products, $depth + 1);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractJsonLdProducts(Crawler $crawler): array
    {
        $products = [];

        foreach ($this->extractJsonLdObjects($crawler) as $obj) {
            $type = $this->normalizeSchemaType($obj['@type'] ?? null);

            if ('ItemList' === $type && isset($obj['itemListElement']) && \is_array($obj['itemListElement'])) {
                foreach ($obj['itemListElement'] as $element) {
                    if (!\is_array($element)) {
                        continue;
                    }
                    $product = isset($element['item']) && \is_array($element['item']) ? $element['item'] : $element;
                    $parsed = $this->parseJsonLdProductNode($product);
                    if (null !== $parsed) {
                        $products[] = $parsed;
                    }
                }
            } elseif ('Product' === $type) {
                $parsed = $this->parseJsonLdProductNode($obj);
                if (null !== $parsed) {
                    $products[] = $parsed;
                }
            }
        }

        return $products;
    }

    /**
     * @param array<string, mixed> $product
     *
     * @return array<string, mixed>|null
     */
    private function parseJsonLdProductNode(array $product): ?array
    {
        $title = isset($product['name']) && \is_string($product['name']) ? trim($product['name']) : '';
        $offers = $product['offers'] ?? null;

        $url = isset($product['url']) && \is_string($product['url']) ? trim($product['url']) : '';
        if ('' === $url && \is_array($offers) && isset($offers['url']) && \is_string($offers['url'])) {
            $url = trim($offers['url']);
        }

        $price = 0.0;
        $outOfStock = false;
        if (\is_array($offers)) {
            $price = $this->extractOfferPrice($offers);
            $outOfStock = $this->areOffersOutOfStock($offers);
        }

        if ('' === $title || '' === $url || $price <= 0.0) {
            return null;
        }

        $images = [];
        if (isset($product['image']) && \is_string($product['image'])) {
            $images[] = $product['image'];
        } elseif (isset($product['image']) && \is_array($product['image'])) {
            foreach ($product['image'] as $img) {
                if (\is_string($img) && '' !== trim($img)) {
                    $images[] = trim($img);
                }
            }
        }

        return [
            'id' => isset($product['sku']) && is_scalar($product['sku']) ? (string) $product['sku'] : null,
            'title' => $title,
            'url' => $url,
            'price' => $price,
            'description' => isset($product['description']) && \is_string($product['description']) ? $product['description'] : null,
            'condition' => $this->extractGradeFromText($title.' '.(string) ($product['description'] ?? '')) ?? 'Reconditionné',
            'images' => $images,
            'out_of_stock' => $outOfStock,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractHtmlCardProducts(Crawler $crawler): array
    {
        $products = [];

        $cards = $crawler->filter('[data-qa="productCard"], article, a[href*="/fr-fr/p/"]');
        $cards->each(function (Crawler $node) use (&$products): void {
            $tagName = strtolower($node->nodeName());
            $linkNode = 'a' === $tagName ? $node : $node->filter('a[href*="/fr-fr/p/"]')->first();
            if (0 === $linkNode->count()) {
                return;
            }

            $href = trim((string) $linkNode->attr('href'));
            if ('' === $href || !str_contains($href, '/fr-fr/p/')) {
                return;
            }

            $cardText = trim((string) preg_replace('/\s+/', ' ', $node->text('')));
            $price = 0.0;
            $priceNode = $node->filter('[data-qa="productCard-price"], [data-test="price"], .price');
            if ($priceNode->count() > 0) {
                $price = $this->parseEuroPrice($priceNode->first()->text(''));
            } elseif (1 === preg_match('/(\d{1,3}(?:[\s.\x{00A0}\x{202F}]\d{3})*(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)\s*€/u', $cardText, $m)) {
                $price = $this->parseEuroPrice($m[1]);
            }

            if ($price <= 0.0) {
                return;
            }

            $title = '';
            $titleNode = $node->filter('h2, h3, [data-test="product-title"], [data-qa="productCard-title"]');
            if ($titleNode->count() > 0) {
                $title = trim($titleNode->first()->text(''));
            } elseif ('' !== trim((string) $linkNode->attr('title'))) {
                $title = trim((string) $linkNode->attr('title'));
            } elseif ('' !== trim((string) $linkNode->attr('aria-label'))) {
                $title = trim((string) $linkNode->attr('aria-label'));
            } else {
                $title = trim((string) preg_replace('/\d+(?:[.,]\d{1,2})?\s*€.*$/u', '', $cardText));
            }

            if ('' === $title) {
                return;
            }

            $images = [];
            $imgNode = $node->filter('img');
            if ($imgNode->count() > 0) {
                $src = trim((string) ($imgNode->first()->attr('src') ?: $imgNode->first()->attr('data-src')));
                if ('' !== $src) {
                    $images[] = $src;
                }
            }

            $products[] = [
                'title' => $title,
                'url' => $href,
                'price' => $price,
                'condition' => $this->extractGradeFromText($cardText) ?? 'Reconditionné',
                'images' => $images,
                'out_of_stock' => false !== stripos($cardText, 'rupture de stock') || false !== stripos($cardText, 'épuisé'),
            ];
        });

        return $products;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractJsonLdObjects(Crawler $crawler): array
    {
        $objects = [];

        $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$objects): void {
            try {
                /** @var mixed $decoded */
                $decoded = $this->decoder->decode($node->text(''), 'json');
            } catch (\Throwable) {
                return;
            }

            if (!\is_array($decoded)) {
                return;
            }

            if (isset($decoded['@graph']) && \is_array($decoded['@graph'])) {
                foreach ($decoded['@graph'] as $item) {
                    if (\is_array($item)) {
                        $objects[] = $item;
                    }
                }

                return;
            }

            if (array_is_list($decoded)) {
                foreach ($decoded as $item) {
                    if (\is_array($item)) {
                        $objects[] = $item;
                    }
                }

                return;
            }

            $objects[] = $decoded;
        });

        return $objects;
    }

    /**
     * @param array<int|string, mixed> $offers
     */
    private function extractOfferPrice(array $offers): float
    {
        foreach (['lowPrice', 'price'] as $key) {
            if (isset($offers[$key])) {
                $val = $this->extractNumericPrice($offers[$key]);
                if ($val > 0.0) {
                    return $val;
                }
            }
        }

        if (isset($offers['offers']) && \is_array($offers['offers'])) {
            return $this->extractOfferPrice($offers['offers']);
        }

        if (array_is_list($offers) && isset($offers[0]) && \is_array($offers[0])) {
            return $this->extractOfferPrice($offers[0]);
        }

        return 0.0;
    }

    /**
     * @param array<int|string, mixed> $offers
     */
    private function areOffersOutOfStock(array $offers): bool
    {
        $availability = $offers['availability'] ?? null;
        if (\is_string($availability)) {
            $lower = strtolower($availability);

            return str_contains($lower, 'outofstock') || str_contains($lower, 'soldout') || str_contains($lower, 'discontinued');
        }

        if (array_is_list($offers) && [] !== $offers) {
            $anyChecked = false;
            foreach ($offers as $offer) {
                if (!\is_array($offer) || !isset($offer['availability'])) {
                    continue;
                }
                $anyChecked = true;
                if (!$this->areOffersOutOfStock($offer)) {
                    return false;
                }
            }

            return $anyChecked;
        }

        return false;
    }

    private function extractNumericPrice(mixed $raw): float
    {
        if (\is_int($raw) || \is_float($raw)) {
            return $raw > 0 ? round((float) $raw, 2) : 0.0;
        }

        if (\is_string($raw)) {
            return $this->parseEuroPrice($raw);
        }

        if (\is_array($raw)) {
            foreach (['amount', 'value', 'price', 'lowPrice', 'min'] as $k) {
                if (isset($raw[$k])) {
                    $parsed = $this->extractNumericPrice($raw[$k]);
                    if ($parsed > 0.0) {
                        return $parsed;
                    }
                }
            }
        }

        return 0.0;
    }

    private function extractCanonicalExternalId(string $url, ?string $explicitId): string
    {
        $path = (string) (parse_url($url, \PHP_URL_PATH) ?? $url);
        if (1 === preg_match('/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $path, $uuidMatch)) {
            return strtolower($uuidMatch[1]);
        }

        if (null !== $explicitId && '' !== trim($explicitId)) {
            return trim($explicitId);
        }

        if (1 === preg_match('#/fr-fr/p/([^/?#]+)#i', $path, $slugMatch)) {
            return strtolower(trim($slugMatch[1]));
        }

        return sha1(strtolower(rtrim($path, '/')));
    }

    private function extractGradeFromText(string $text): ?string
    {
        $lower = mb_strtolower($text);

        if (str_contains($lower, 'premium') || str_contains($lower, 'parfait') || str_contains($lower, 'mint')) {
            return 'Parfait état';
        }
        if (str_contains($lower, 'très bon') || str_contains($lower, 'tres bon') || str_contains($lower, 'very good')) {
            return 'Très bon état';
        }
        if (str_contains($lower, 'correct') || str_contains($lower, 'fair')) {
            return 'État correct';
        }

        return null;
    }

    private function matchesGradeFilter(string $condition, string $gradeFilter): bool
    {
        if ('all' === $gradeFilter) {
            return true;
        }

        $lower = mb_strtolower($condition);
        if ('mint' === $gradeFilter) {
            return str_contains($lower, 'parfait') || str_contains($lower, 'premium') || str_contains($lower, 'mint');
        }

        if ('good_plus' === $gradeFilter) {
            return !str_contains($lower, 'correct') && !str_contains($lower, 'fair');
        }

        return true;
    }

    private function normalizeSchemaType(mixed $rawType): string
    {
        if (\is_string($rawType)) {
            return $rawType;
        }
        if (\is_array($rawType) && isset($rawType[0]) && \is_string($rawType[0])) {
            return $rawType[0];
        }

        return '';
    }
}
