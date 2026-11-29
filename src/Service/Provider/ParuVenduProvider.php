<?php

declare(strict_types=1);

namespace App\Service\Provider;

use App\Dto\Provider\FetchedListingDto;
use App\Dto\Provider\ListingDetailsDto;
use App\Dto\Provider\ProviderOptionDefinition;
use Symfony\Component\DomCrawler\Crawler;

class ParuVenduProvider extends AbstractHttpListingProvider
{
    private const BASE_URL = 'https://www.paruvendu.fr';
    private const SEARCH_URL = 'https://www.paruvendu.fr/mondebarras/listefo/default/default/';
    private const ITEMS_PER_PAGE = 25;
    private const MIN_REQUEST_INTERVAL_MS = 1500;
    private const BLOCK_COOLDOWN_SECONDS = 900;

    public function getName(): string
    {
        return 'paruvendu';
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
                    'all' => 'All Mon Débarras Second-Hand Sellers',
                ],
                help: 'Exclusively crawls ParuVendu Mon Débarras (second-hand classifieds).',
            ),
            new ProviderOptionDefinition(
                name: 'location',
                label: 'Postal Code or Department',
                type: ProviderOptionDefinition::TYPE_TEXT,
                default: '',
                placeholder: 'e.g. 69001, 75, 33000',
            ),
            new ProviderOptionDefinition(
                name: 'radius_km',
                label: 'Radius (km)',
                type: ProviderOptionDefinition::TYPE_NUMBER,
                default: 30,
                placeholder: '30',
                min: 5,
                max: 200,
            ),
            new ProviderOptionDefinition(
                name: 'exclude_sold',
                label: 'Exclude Expired / Sold Ads',
                type: ProviderOptionDefinition::TYPE_CHECKBOX,
                default: true,
            ),
            new ProviderOptionDefinition(
                name: 'min_price',
                label: 'Min Price (EUR)',
                type: ProviderOptionDefinition::TYPE_NUMBER,
                default: null,
                placeholder: 'Optional (skip 1 EUR ads)',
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
                $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on ParuVendu ad page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            if (200 !== $statusCode) {
                return null;
            }

            $html = $response->getContent(false);
            if ('' === trim($html)) {
                return null;
            }

            if ($this->isAntiBotChallengeHtml($html, ['mondebarras', 'paruvendu', 'debarras-annonce', 'application/ld+json'])) {
                $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on ParuVendu ad page', self::BLOCK_COOLDOWN_SECONDS);

                return new ListingDetailsDto(rateLimited: true);
            }

            $lower = mb_strtolower($html);
            $isSold = str_contains($lower, "annonce n'est plus disponible")
                || str_contains($lower, 'annonce expirée')
                || str_contains($lower, 'annonce désactivée');

            $crawler = new Crawler($html, self::BASE_URL);
            $description = null;
            $condition = null;
            $images = [];

            foreach (['.im12_txt_ann', '#txt_ann', '.txt_ann', '.annonce_description', '[itemprop="description"]', '.pv-description'] as $selector) {
                $node = $crawler->filter($selector);
                if ($node->count() > 0 && '' !== trim($node->first()->text(''))) {
                    $description = trim((string) preg_replace('/\s+/', ' ', $node->first()->text('')));
                    break;
                }
            }

            if (null === $description) {
                $meta = $crawler->filter('meta[name="description"]');
                if ($meta->count() > 0 && '' !== trim((string) $meta->attr('content'))) {
                    $description = trim((string) $meta->attr('content'));
                }
            }

            $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use (&$description, &$images): void {
                try {
                    /** @var mixed $decoded */
                    $decoded = $this->decoder->decode($node->text(''), 'json');
                } catch (\Throwable) {
                    return;
                }
                if (!\is_array($decoded) || 'Product' !== ($decoded['@type'] ?? null)) {
                    return;
                }
                if (null === $description && isset($decoded['description']) && \is_string($decoded['description'])) {
                    $description = trim($decoded['description']);
                }
                if (isset($decoded['image']) && \is_string($decoded['image'])) {
                    $images[] = $decoded['image'];
                }
            });

            return new ListingDetailsDto(
                description: $description,
                conditionState: $condition ?? 'Occasion',
                imageUrls: array_values(array_unique($images)),
                isSoldOrUnavailable: $isSold,
            );
        } catch (\Throwable $e) {
            $this->logger->debug('Failed to fetch ParuVendu ad details.', [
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
            $this->logger->info('Skipping ParuVendu search for "{query}" while provider is in cooldown.', [
                'query' => $cleanQuery,
            ]);

            return [];
        }

        $opts = $this->normalizeOptions($options);
        $effectiveLimit = (null !== $limit && $limit > 0) ? $limit : null;
        $baseQuery = $this->buildQueryParams($cleanQuery, $maxPrice, $opts);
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
                    $params['p'] = (string) $page;
                }

                $response = $this->httpClient->request('GET', self::SEARCH_URL, [
                    'timeout' => 10.0,
                    'headers' => $this->defaultHeaders(),
                    'query' => $params,
                ]);

                $statusCode = $response->getStatusCode();
                if (\in_array($statusCode, [403, 429], true)) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), $statusCode, 'Anti-bot / rate-limit response on ParuVendu search', self::BLOCK_COOLDOWN_SECONDS);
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

                if ($this->isAntiBotChallengeHtml($html, ['mondebarras', 'paruvendu', 'debarras-annonce', 'ergov3-annonce', 'application/ld+json'])) {
                    $ssrBlocked = true;
                    $this->providerHealth?->markBlocked($this->getName(), 403, 'Anti-bot challenge on ParuVendu search', self::BLOCK_COOLDOWN_SECONDS);
                    break;
                }

                if (1 === $page && str_contains($html, '<body')) {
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
                return [];
            }

            return $this->fallbackOrEmpty($cleanQuery, $maxPrice, $effectiveLimit, 'No ParuVendu listings parsed');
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
        $params = [
            'fulltext' => $cleanQuery,
        ];

        if ('newest' === ($opts['sort'] ?? 'relevance')) {
            $params['tri'] = 'dateDesc';
        } elseif ('price_asc' === ($opts['sort'] ?? 'relevance')) {
            $params['tri'] = 'prixAsc';
        }

        if ('private' === ($opts['owner_type'] ?? 'private')) {
            $params['codPro'] = 'off';
        }

        if (is_numeric($opts['min_price'] ?? null) && (float) $opts['min_price'] > 0.0) {
            $params['px0'] = (string) (int) floor((float) $opts['min_price']);
        }

        if (null !== $maxPrice && $maxPrice > 0.0) {
            $params['px1'] = (string) (int) ceil($maxPrice * 1.5);
        }

        $location = \is_string($opts['location'] ?? null) ? trim($opts['location']) : '';
        if ('' !== $location) {
            $params['lo'] = $location;
            $radiusKm = is_numeric($opts['radius_km'] ?? null) ? max(5, min(200, (int) $opts['radius_km'])) : 30;
            $params['ray'] = (string) $radiusKm;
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

        $cards = $crawler->filter('div.debarras-annonce, div[class*="ergov3-annonce"], div[class*="annonce"], article');
        $cards->each(function (Crawler $card) use (&$listings, &$seenIds, $limit): void {
            if (null !== $limit && \count($listings) >= $limit) {
                return;
            }

            $linkNode = $this->findAdLink($card);
            if (null === $linkNode) {
                return;
            }

            $href = trim((string) $linkNode->attr('href'));
            $cardDataId = trim((string) $card->attr('data-id'));
            $externalId = $this->extractAdId($href, $cardDataId);
            if ('' === $externalId || isset($seenIds[$externalId])) {
                return;
            }

            $cardText = trim((string) preg_replace('/\s+/', ' ', $card->text('')));
            // Skip explicit commercial brand-new listings
            if (1 === preg_match('/\b(?:état|etat)\s*:\s*neuf\b/iu', $cardText)) {
                return;
            }

            $title = '';
            $titleNode = $card->filter('h2, h3, .ergov3-h3, [class*="title"]');
            if ($titleNode->count() > 0) {
                $title = trim((string) preg_replace('/\s+/', ' ', $titleNode->first()->text('')));
            } else {
                $boldSpan = $card->filter('p span.font-semibold, p span.block');
                if ($boldSpan->count() > 0) {
                    $title = trim((string) preg_replace('/\s+/', ' ', $boldSpan->first()->text('')));
                } else {
                    $title = trim((string) ($linkNode->attr('title') ?: $linkNode->text('')));
                }
            }

            if ('' === $title) {
                return;
            }

            $price = 0.0;
            $priceNodes = $card->filter('[class*="price"], [class*="prix"], .text-red');
            if ($priceNodes->count() > 0) {
                $priceNodes->each(function (Crawler $pNode) use (&$price): void {
                    if ($price > 0.0) {
                        return;
                    }
                    $candidatePrice = $this->parseEuroPrice($pNode->text(''));
                    if ($candidatePrice > 0.0) {
                        $price = $candidatePrice;
                    }
                });
            }
            if ($price <= 0.0 && 1 === preg_match('/(\d{1,3}(?:[\s.\x{00A0}\x{202F}]\d{3})*(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)\s*€/u', $cardText, $m)) {
                $price = $this->parseEuroPrice($m[1]);
            }

            if ($price <= 0.0) {
                return;
            }

            $images = [];
            $imgNode = $card->filter('img');
            if ($imgNode->count() > 0) {
                $src = trim((string) ($imgNode->first()->attr('data-src') ?: $imgNode->first()->attr('src')));
                if ('' !== $src && str_starts_with($src, 'http') && !str_contains(strtolower($src), 'novisu')) {
                    $images[] = $src;
                }
            }

            $snippetNode = $card->filter('p, [class*="desc"]');
            $snippet = $snippetNode->count() > 0
                ? trim((string) preg_replace('/\s+/', ' ', $snippetNode->first()->text('')))
                : null;

            $url = str_starts_with($href, 'http') ? $href : self::BASE_URL.'/'.ltrim($href, '/');
            $seenIds[$externalId] = true;

            $listings[] = new FetchedListingDto(
                provider: $this->getName(),
                externalId: $externalId,
                title: $title,
                price: $price,
                url: $url,
                description: '' !== (string) $snippet ? $snippet : null,
                currency: 'EUR',
                imageUrls: $images,
                conditionState: 'Occasion',
                publishedAt: new \DateTimeImmutable(),
            );
        });

        return $listings;
    }

    private function findAdLink(Crawler $card): ?Crawler
    {
        $matched = null;
        $card->filter('a[href]')->each(static function (Crawler $a) use (&$matched): void {
            if (null !== $matched) {
                return;
            }

            $href = trim((string) $a->attr('href'));
            if ('' === $href || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'javascript:')) {
                return;
            }
            if (str_contains($href, '/listefo/') || str_contains($href, '/avis-recherche/') || str_contains($href, '/depose-annonce')) {
                return;
            }

            if (1 === preg_match('/\d{7,15}A1K[A-Z0-9]+/i', $href)
                || 1 === preg_match('/WB\d{5,15}/i', $href)
                || str_contains($href, '/mondebarras/')
                || str_contains($href, '/annonces/')
            ) {
                $matched = $a;
            }
        });

        return $matched;
    }

    private function extractAdId(string $href, string $dataId = ''): string
    {
        if (1 === preg_match('/(WB\d{5,15})/i', $href, $m)) {
            return strtoupper($m[1]);
        }
        if ('' !== $dataId && 1 === preg_match('/^[A-Za-z0-9_-]{4,32}$/', $dataId)) {
            return $dataId;
        }
        if (1 === preg_match('~/(\d{7,15})A1K[A-Z0-9]+~i', $href, $m)) {
            return $m[1];
        }
        if (1 === preg_match('/-(\d{6,15})(?:\/|\?|$)/', $href, $m)) {
            return $m[1];
        }

        $path = (string) (parse_url($href, \PHP_URL_PATH) ?? $href);

        return '' !== trim($path, '/') ? sha1(strtolower(rtrim($path, '/'))) : '';
    }
}
