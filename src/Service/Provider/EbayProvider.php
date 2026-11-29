<?php

declare(strict_types=1);

namespace App\Service\Provider;

use App\Dto\Provider\FetchedListingDto;
use App\Dto\Provider\ListingDetailsDto;
use App\Dto\Provider\ProviderOptionDefinition;
use Symfony\Component\DomCrawler\Crawler;

class EbayProvider extends AbstractHttpListingProvider
{
    private const BASE_URL = 'https://www.ebay.fr';
    private const SEARCH_URL = 'https://www.ebay.fr/sch/i.html';
    private const ITEMS_PER_PAGE = 60;
    private const MIN_REQUEST_INTERVAL_MS = 1500;
    private const BLOCK_COOLDOWN_SECONDS = 900;

    /**
     * eBay condition IDs strictly restricted to pre-owned / refurbished items.
     * NEVER includes 1000 (Brand New) or 1500 (New Other / Open Box retail).
     */
    private const CONDITION_ALL_SECOND_HAND = '2000|2010|2020|2030|2500|3000';
    private const CONDITION_USED_ONLY = '3000';
    private const CONDITION_REFURBISHED_ONLY = '2000|2010|2020|2030|2500';
    private const CONDITION_FOR_PARTS = '7000';

    public function getName(): string
    {
        return 'ebay';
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
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on eBay item page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            if (200 !== $statusCode) {
                return null;
            }

            $html = $response->getContent(false);
            if ('' === trim($html)) {
                return null;
            }

            if ($this->isAntiBotChallengeHtml($html, ['application/ld+json', 'ux-labels-values', 'x-item-title'])) {
                $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge detected on eBay item page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            $lowerHtml = mb_strtolower($html);
            $isSold = str_contains($lowerHtml, "cet objet n'est plus disponible")
                || str_contains($lowerHtml, 'cette vente est terminée')
                || str_contains($lowerHtml, 'this listing has ended')
                || str_contains($lowerHtml, 'out of stock');

            $crawler = new Crawler($html, self::BASE_URL);
            $description = null;
            $brand = null;
            $condition = null;
            $images = [];
            $attributes = [];

            $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$description, &$brand, &$images, &$isSold): void {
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
                $availability = (string) ($decoded['offers']['availability'] ?? '');
                if (str_contains(strtolower($availability), 'outofstock') || str_contains(strtolower($availability), 'soldout')) {
                    $isSold = true;
                }
            });

            $crawler->filter('.ux-labels-values')->each(function (Crawler $row) use (&$attributes, &$brand, &$condition): void {
                $labelNode = $row->filter('.ux-labels-values__labels');
                $valueNode = $row->filter('.ux-labels-values__values');
                if (0 === $labelNode->count() || 0 === $valueNode->count()) {
                    return;
                }

                $label = trim(rtrim((string) preg_replace('/\s+/', ' ', $labelNode->first()->text('')), ': '));
                $value = trim((string) preg_replace('/\s+/', ' ', $valueNode->first()->text('')));
                if ('' === $label || '' === $value) {
                    return;
                }

                $attributes[$label] = $value;
                $lowerLabel = mb_strtolower($label);
                if (null === $brand && ('marque' === $lowerLabel || 'brand' === $lowerLabel)) {
                    $brand = $value;
                }
                if (null === $condition && ('état' === $lowerLabel || 'etat' === $lowerLabel || 'condition' === $lowerLabel)) {
                    $condition = $value;
                }
            });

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
                brand: $brand,
                attributes: $attributes,
                conditionState: $condition,
                imageUrls: array_values(array_unique($images)),
                isSoldOrUnavailable: $isSold,
            );
        } catch (\Throwable $e) {
            $this->logger->debug('Failed to fetch eBay item details.', [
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
        $baseQueryParams = $this->buildQueryParams($cleanQuery, $maxPrice, $opts);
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

                $pageParams = $baseQueryParams;
                if ($page > 1) {
                    $pageParams['_pgn'] = (string) $page;
                }

                $response = $this->httpClient->request('GET', self::SEARCH_URL, [
                    'timeout' => 10.0,
                    'headers' => $this->defaultHeaders(),
                    'query' => $pageParams,
                ]);

                $statusCode = $response->getStatusCode();
                if (\in_array($statusCode, [403, 429], true)) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on eBay search', self::BLOCK_COOLDOWN_SECONDS);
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

                if ($this->isAntiBotChallengeHtml($html, ['srp-results', 's-item', 's-card'])) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge page on eBay search', self::BLOCK_COOLDOWN_SECONDS);
                    break;
                }

                if (1 === $page && (str_contains($html, 'srp-results') || str_contains($html, 's-item') || str_contains($html, 's-card') || str_contains($html, '<body'))) {
                    $ssrSucceeded = true;
                }

                $remaining = null !== $effectiveLimit ? ($effectiveLimit - \count($collected)) : null;
                $pageItems = $this->parseSearchHtml($html, $remaining, $seenIds);
                if ([] === $pageItems) {
                    break;
                }

                foreach ($pageItems as $dto) {
                    $collected[] = $dto;
                }

                if (\count($pageItems) < 20) {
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

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No eBay second-hand items parsed');
        } catch (\Throwable $e) {
            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $opts
     *
     * @return array<string, string>
     */
    private function buildQueryParams(string $cleanQuery, ?float $maxPrice, array $opts): array
    {
        $conditionScope = \is_string($opts['condition_scope'] ?? null) ? $opts['condition_scope'] : 'all_second_hand';
        $conditionParam = match ($conditionScope) {
            'used_only' => self::CONDITION_USED_ONLY,
            'refurbished_only' => self::CONDITION_REFURBISHED_ONLY,
            default => self::CONDITION_ALL_SECOND_HAND,
        };
        if (true === ($opts['include_for_parts'] ?? false)) {
            $conditionParam .= '|'.self::CONDITION_FOR_PARTS;
        }

        $sortParam = match ($opts['sort'] ?? 'relevance') {
            'newest' => '10',
            'price_asc' => '15',
            default => '12',
        };

        $prefLoc = match ($opts['location_scope'] ?? 'eu') {
            'france' => '1',
            'worldwide' => '2',
            default => '3',
        };

        $params = [
            '_nkw' => $cleanQuery,
            'LH_ItemCondition' => $conditionParam,
            '_sop' => $sortParam,
            'LH_PrefLoc' => $prefLoc,
            '_ipg' => (string) self::ITEMS_PER_PAGE,
        ];

        if ('buy_it_now' === ($opts['listing_format'] ?? 'buy_it_now')) {
            $params['LH_BIN'] = '1';
        }

        if (is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0) {
            $params['_udlo'] = (string) (int) floor((float) $opts['min_price']);
        }

        if (null !== $maxPrice && $maxPrice > 0.0) {
            $params['_udhi'] = (string) (int) ceil($maxPrice * 1.5);
        }

        return $params;
    }

    /**
     * @param array<string, bool> $seenIds
     *
     * @return list<FetchedListingDto>
     */
    private function parseSearchHtml(string $html, ?int $limit, array &$seenIds): array
    {
        $crawler = new Crawler($html, self::BASE_URL);
        $listings = [];

        $cards = $crawler->filter('li.s-item, li.s-card, .srp-results li[data-view]');
        $cards->each(function (Crawler $card) use (&$listings, &$seenIds, $limit): void {
            if (null !== $limit && \count($listings) >= $limit) {
                return;
            }

            $linkNode = $card->filter('a.s-item__link, a.s-card__link, a[href*="/itm/"]');
            if (0 === $linkNode->count()) {
                return;
            }

            $href = trim((string) $linkNode->first()->attr('href'));
            if (1 !== preg_match('~/itm/(?:[^/?#]+/)?(\d{8,15})~', $href, $idMatch)) {
                return;
            }

            $externalId = $idMatch[1];
            if ('123456' === $externalId || isset($seenIds[$externalId])) {
                return;
            }

            $titleNode = $card->filter('.s-item__title, .s-card__title, h3');
            $title = $titleNode->count() > 0 ? trim((string) preg_replace('/\s+/', ' ', $titleNode->first()->text(''))) : '';
            $title = trim((string) preg_replace('/^(?:Nouvelle annonce|New Listing)\s*/iu', '', $title));
            if ('' === $title || 0 === strcasecmp($title, 'Shop on eBay')) {
                return;
            }

            $conditionNode = $card->filter('.SECONDARY_INFO, .s-item__subtitle, .s-card__subtitle');
            $condition = $conditionNode->count() > 0
                ? trim((string) preg_replace('/\s+/', ' ', $conditionNode->first()->text('')))
                : 'Occasion';

            // Hard safety guardrail: never let promoted Brand New items slip through
            if ($this->isBrandNewCondition($condition)) {
                return;
            }

            $priceNode = $card->filter('.s-item__price, .s-card__price');
            if (0 === $priceNode->count()) {
                return;
            }
            $rawPriceText = trim($priceNode->first()->text(''));
            // For range prices ("20,00 EUR à 45,00 EUR"), take the lower bound
            $firstSegment = preg_split('/\s+(?:à|to)\s+/iu', $rawPriceText)[0] ?? $rawPriceText;
            $price = $this->parseEuroPrice($firstSegment);
            if ($price <= 0.0) {
                return;
            }

            $images = [];
            $imgNode = $card->filter('img');
            if ($imgNode->count() > 0) {
                $src = trim((string) ($imgNode->first()->attr('src') ?: $imgNode->first()->attr('data-src')));
                if ('' !== $src && str_starts_with($src, 'http') && !str_contains($src, 's-l64')) {
                    $images[] = $src;
                }
            }

            $canonicalUrl = sprintf('%s/itm/%s', self::BASE_URL, $externalId);
            $seenIds[$externalId] = true;

            $listings[] = new FetchedListingDto(
                provider: $this->getName(),
                externalId: $externalId,
                title: $title,
                price: $price,
                url: $canonicalUrl,
                description: sprintf('%s | État: %s', $title, '' !== $condition ? $condition : 'Occasion'),
                currency: 'EUR',
                imageUrls: $images,
                conditionState: '' !== $condition ? $condition : 'Occasion',
                publishedAt: new \DateTimeImmutable(),
            );
        });

        return $listings;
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

        return 1 === preg_match('/^(?:neuf|neuf\s*\(autre\)|tout\s+neuf|brand\s*new|neu)(?:\b|$)/iu', $clean);
    }
}
