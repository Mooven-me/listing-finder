<?php

declare(strict_types=1);

namespace App\Service\Provider;

use App\Dto\Provider\FetchedListingDto;
use App\Dto\Provider\ListingDetailsDto;
use App\Dto\Provider\ProviderOptionDefinition;
use Symfony\Component\DomCrawler\Crawler;

class LabelEmmausProvider extends AbstractHttpListingProvider
{
    private const BASE_URL = 'https://www.label-emmaus.co';
    private const SEARCH_URL = 'https://www.label-emmaus.co/fr/catalogue/';
    private const ITEMS_PER_PAGE = 60;
    private const MIN_REQUEST_INTERVAL_MS = 1500;
    private const BLOCK_COOLDOWN_SECONDS = 900;

    public function getName(): string
    {
        return 'labelemmaus';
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
                name: 'condition_filter',
                label: 'Second-Hand Condition',
                type: ProviderOptionDefinition::TYPE_SELECT,
                default: 'all',
                choices: [
                    'all' => 'All Second-Hand & Refurbished',
                    'very_good_plus' => 'Comme neuf / Très bon état',
                    'refurbished' => 'Reconditionné Only',
                ],
                help: 'Label Emmaüs exclusively lists solidarity second-hand & refurbished items.',
            ),
            new ProviderOptionDefinition(
                name: 'exclude_sold',
                label: 'Exclude Out-of-Stock Items',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
                help: 'Only fetch in-stock Emmaüs items.',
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
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on Label Emmaüs product page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            if (200 !== $statusCode) {
                return null;
            }

            $html = $response->getContent(false);
            if ('' === trim($html)) {
                return null;
            }

            if ($this->isAntiBotChallengeHtml($html, ['application/ld+json', 'label-emmaus'])) {
                $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on Label Emmaüs product page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            $crawler = new Crawler($html, self::BASE_URL);
            $description = null;
            $brand = null;
            $condition = 'Occasion Emmaüs';
            $images = [];
            $attributes = [];
            $isSold = false;

            $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$description, &$brand, &$condition, &$images, &$attributes, &$isSold): void {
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
                if (isset($decoded['image']) && \is_string($decoded['image'])) {
                    $images[] = $decoded['image'];
                } elseif (isset($decoded['image']) && \is_array($decoded['image'])) {
                    foreach ($decoded['image'] as $img) {
                        if (\is_string($img) && '' !== trim($img)) {
                            $images[] = trim($img);
                        }
                    }
                }
                if (isset($decoded['offers']) && \is_array($decoded['offers'])) {
                    $avail = strtolower((string) ($decoded['offers']['availability'] ?? ''));
                    if (str_contains($avail, 'outofstock') || str_contains($avail, 'soldout')) {
                        $isSold = true;
                    }
                    $cond = strtolower((string) ($decoded['offers']['itemCondition'] ?? ''));
                    if (str_contains($cond, 'refurbished')) {
                        $condition = 'Reconditionné';
                    }
                    if (isset($decoded['offers']['seller']['name']) && \is_string($decoded['offers']['seller']['name'])) {
                        $attributes['Boutique'] = trim($decoded['offers']['seller']['name']);
                    }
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
            $this->logger->debug('Failed to fetch Label Emmaüs product details.', [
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
            $this->logger->info('Skipping Label Emmaüs search for "{query}" while provider is in cooldown.', [
                'query' => $cleanQuery,
            ]);

            return [];
        }

        $opts = $this->normalizeOptions($options);
        $effectiveLimit = (null !== $limit && $limit > 0) ? $limit : null;
        $minPrice = is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0 ? (float) $opts['min_price'] : null;
        $maxPriceCap = (null !== $maxPrice && $maxPrice > 0.0) ? round($maxPrice * 1.5, 2) : null;
        $excludeSold = (bool) ($opts['exclude_sold'] ?? true);
        $conditionFilter = \is_string($opts['condition_filter'] ?? null) ? $opts['condition_filter'] : 'all';

        $baseQuery = ['q' => $cleanQuery];
        if ('newest' === ($opts['sort'] ?? 'relevance')) {
            $baseQuery['tri'] = 'recent';
        } elseif ('price_asc' === ($opts['sort'] ?? 'relevance')) {
            $baseQuery['tri'] = 'price_asc';
        }
        if (null !== $minPrice) {
            $baseQuery['price_min'] = (string) (int) floor($minPrice);
        }
        if (null !== $maxPriceCap) {
            $baseQuery['price_max'] = (string) (int) ceil($maxPriceCap);
        }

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

                $params = $baseQuery;
                if ($page > 1) {
                    $params['page'] = (string) $page;
                }

                $response = $this->httpClient->request('GET', self::SEARCH_URL, [
                    'timeout' => 10.0,
                    'headers' => $this->defaultHeaders(),
                    'query' => $params,
                ]);

                $statusCode = $response->getStatusCode();
                if (\in_array($statusCode, [403, 429], true)) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on Label Emmaüs search', self::BLOCK_COOLDOWN_SECONDS);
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

                if ($this->isAntiBotChallengeHtml($html, ['application/ld+json', 'product-card', 'catalogue-card', 'label-emmaus'])) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on Label Emmaüs search', self::BLOCK_COOLDOWN_SECONDS);
                    break;
                }

                if (1 === $page && str_contains($html, '<body')) {
                    $ssrSucceeded = true;
                }

                $remaining = null !== $effectiveLimit ? ($effectiveLimit - \count($collected)) : null;
                $pageItems = $this->parseSearchHtml($html, $remaining, $seenIds, $minPrice, $maxPriceCap, $excludeSold, $conditionFilter);
                if ([] === $pageItems) {
                    break;
                }

                foreach ($pageItems as $dto) {
                    $collected[] = $dto;
                }

                if (\count($pageItems) < 12) {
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

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No Label Emmaüs items parsed');
        } catch (\Throwable $e) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, $e->getMessage());
        }
    }

    /**
     * @param array<string, bool> $seenIds
     *
     * @return list<FetchedListingDto>
     */
    private function parseSearchHtml(
        string $html,
        ?int $limit,
        array &$seenIds,
        ?float $minPrice,
        ?float $maxPriceCap,
        bool $excludeSold,
        string $conditionFilter,
    ): array {
        $crawler = new Crawler($html, self::BASE_URL);
        $listings = [];

        // Strategy 1: JSON-LD ItemList / Product
        $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$listings, &$seenIds, $limit, $minPrice, $maxPriceCap, $excludeSold, $conditionFilter): void {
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
                $rawUrl = isset($prod['url']) && \is_string($prod['url']) ? trim($prod['url']) : (string) ($prod['offers']['url'] ?? '');
                $price = isset($prod['offers']['price']) ? $this->parseEuroPrice((string) $prod['offers']['price']) : 0.0;
                $avail = strtolower((string) ($prod['offers']['availability'] ?? ''));

                if ($excludeSold && (str_contains($avail, 'outofstock') || str_contains($avail, 'soldout'))) {
                    continue;
                }

                $condText = str_contains(strtolower((string) ($prod['offers']['itemCondition'] ?? '')), 'refurbished')
                    ? 'Reconditionné'
                    : 'Occasion Emmaüs';

                $dto = $this->createListingDto(
                    title: $title,
                    rawUrl: $rawUrl,
                    price: $price,
                    condition: $condText,
                    description: isset($prod['description']) && \is_string($prod['description']) ? trim($prod['description']) : null,
                    images: isset($prod['image']) && \is_string($prod['image']) ? [$prod['image']] : [],
                    seenIds: $seenIds,
                    minPrice: $minPrice,
                    maxPriceCap: $maxPriceCap,
                    conditionFilter: $conditionFilter,
                );
                if (null !== $dto) {
                    $listings[] = $dto;
                }
            }
        });

        if ([] !== $listings) {
            return $listings;
        }

        // Strategy 2: HTML Product Grid Cards
        $cards = $crawler->filter('article, .product-card, [class*="product-item"], [class*="ProductCard"]');
        $cards->each(function (Crawler $card) use (&$listings, &$seenIds, $limit, $minPrice, $maxPriceCap, $excludeSold, $conditionFilter): void {
            if (null !== $limit && \count($listings) >= $limit) {
                return;
            }

            $linkNode = $card->filter('a[href*="/fr/"]')->reduce(static function (Crawler $a): bool {
                $candidateHref = trim((string) $a->attr('href'));
                if ('' === $candidateHref || str_contains($candidateHref, '#')) {
                    return false;
                }

                return !str_contains($candidateHref, '/nos-objets')
                    && !str_contains($candidateHref, '/catalogue')
                    && !str_contains($candidateHref, '/commander/')
                    && !str_contains($candidateHref, '/ajax/');
            });
            if (0 === $linkNode->count()) {
                return;
            }

            $href = trim((string) $linkNode->first()->attr('href'));
            if ('' === $href) {
                return;
            }

            $cardText = trim((string) preg_replace('/\s+/', ' ', $card->text('')));
            if ($excludeSold && (false !== stripos($cardText, 'épuisé') || false !== stripos($cardText, 'vendu'))) {
                return;
            }

            $ga4 = [];
            $rawGa4 = trim((string) $card->attr('data-ga4-item'));
            if ('' !== $rawGa4) {
                try {
                    /** @var mixed $decodedGa4 */
                    $decodedGa4 = $this->decoder->decode($rawGa4, 'json');
                    if (\is_array($decodedGa4)) {
                        $ga4 = $decodedGa4;
                    }
                } catch (\Throwable) {
                    $ga4 = [];
                }
            }

            $preferredId = trim((string) $card->attr('data-id'));
            if ('' === $preferredId) {
                $preferredId = trim((string) $linkNode->first()->attr('data-offer_id'));
            }
            if ('' === $preferredId && isset($ga4['item_id']) && is_scalar($ga4['item_id'])) {
                $preferredId = trim((string) $ga4['item_id']);
            }

            $titleNode = $card->filter('h2, h3, .product-title, [class*="title"], [class*="name"]');
            $title = $titleNode->count() > 0
                ? trim((string) preg_replace('/\s+/', ' ', $titleNode->first()->text('')))
                : trim((string) ($linkNode->first()->attr('title') ?: $linkNode->first()->text('')));

            $priceNode = $card->filter('.product-price-default-color, [class*="price"], [class*="prix"]');
            $price = $priceNode->count() > 0 ? $this->parseEuroPrice($priceNode->first()->text('')) : 0.0;
            if ($price <= 0.0 && isset($ga4['price']) && is_numeric($ga4['price'])) {
                $price = round((float) $ga4['price'], 2);
            }
            if ($price <= 0.0 && 1 === preg_match('/(\d+(?:[.,]\d{1,2})?)\s*€/u', $cardText, $m)) {
                $price = $this->parseEuroPrice($m[1]);
            }

            $images = [];
            $imgNode = $card->filter('img');
            if ($imgNode->count() > 0) {
                $src = trim((string) ($imgNode->first()->attr('data-src') ?: $imgNode->first()->attr('src')));
                if ('' !== $src) {
                    $images[] = str_starts_with($src, 'http') ? $src : self::BASE_URL.'/'.ltrim($src, '/');
                }
            }

            $condition = $this->extractConditionFromText($cardText);

            $dto = $this->createListingDto(
                title: $title,
                rawUrl: $href,
                price: $price,
                condition: $condition,
                description: null,
                images: $images,
                seenIds: $seenIds,
                minPrice: $minPrice,
                maxPriceCap: $maxPriceCap,
                conditionFilter: $conditionFilter,
                preferredId: '' !== $preferredId ? $preferredId : null,
            );
            if (null !== $dto) {
                $listings[] = $dto;
            }
        });

        return $listings;
    }

    /**
     * @param list<string>        $images
     * @param array<string, bool> $seenIds
     */
    private function createListingDto(
        string $title,
        string $rawUrl,
        float $price,
        string $condition,
        ?string $description,
        array $images,
        array &$seenIds,
        ?float $minPrice,
        ?float $maxPriceCap,
        string $conditionFilter,
        ?string $preferredId = null,
    ): ?FetchedListingDto {
        if ('' === $title || '' === $rawUrl || $price <= 0.0) {
            return null;
        }
        if (null !== $minPrice && $price < $minPrice) {
            return null;
        }
        if (null !== $maxPriceCap && $price > $maxPriceCap) {
            return null;
        }
        if (!$this->matchesConditionFilter($condition, $conditionFilter)) {
            return null;
        }

        $url = str_starts_with($rawUrl, 'http') ? $rawUrl : self::BASE_URL.'/'.ltrim($rawUrl, '/');
        $path = (string) (parse_url($url, \PHP_URL_PATH) ?? $url);
        if (null !== $preferredId && '' !== $preferredId) {
            $externalId = $preferredId;
        } else {
            $externalId = 1 === preg_match('/-(\d{4,15})\/?$/', $path, $m)
                ? $m[1]
                : sha1(strtolower(rtrim($path, '/')));
        }

        if (isset($seenIds[$externalId])) {
            return null;
        }

        $seenIds[$externalId] = true;

        return new FetchedListingDto(
            provider: $this->getName(),
            externalId: $externalId,
            title: $title,
            price: $price,
            url: $url,
            description: $description,
            currency: 'EUR',
            imageUrls: $images,
            conditionState: $condition,
            publishedAt: new \DateTimeImmutable(),
        );
    }

    private function extractConditionFromText(string $text): string
    {
        $lower = mb_strtolower($text);
        if (str_contains($lower, 'reconditionn')) {
            return 'Reconditionné';
        }
        if (str_contains($lower, 'comme neuf')) {
            return 'Comme neuf';
        }
        if (str_contains($lower, 'très bon état') || str_contains($lower, 'tres bon etat')) {
            return 'Très bon état';
        }
        if (str_contains($lower, 'bon état') || str_contains($lower, 'bon etat')) {
            return 'Bon état';
        }

        return 'Occasion Emmaüs';
    }

    private function matchesConditionFilter(string $condition, string $filter): bool
    {
        if ('all' === $filter) {
            return true;
        }
        $lower = mb_strtolower($condition);
        if ('refurbished' === $filter) {
            return str_contains($lower, 'reconditionn');
        }
        if ('very_good_plus' === $filter) {
            return str_contains($lower, 'comme neuf') || str_contains($lower, 'très bon') || str_contains($lower, 'tres bon') || str_contains($lower, 'reconditionn');
        }

        return true;
    }
}
