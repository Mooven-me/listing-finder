<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Provider\EbayProvider;
use App\Service\Provider\ListingProviderRegistry;
use App\Service\Provider\MockListingProvider;
use App\Service\Provider\ProviderHealthService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class EbayProviderTest extends TestCase
{
    public function testMintsAndCachesOAuthTokenQueriesBrowseApiWithStrictSecondHandFiltersAndDropsNewItems(): void
    {
        /** @var list<array{method: string, url: string, options: array<string, mixed>}> $captured */
        $captured = [];

        $tokenPayload = (string) json_encode([
            'access_token' => 'ebay-test-app-token',
            'expires_in' => 7200,
            'token_type' => 'Application Access Token',
        ]);

        $searchPayload = (string) json_encode([
            'total' => 2,
            'offset' => 0,
            'limit' => 10,
            'itemSummaries' => [
                [
                    'itemId' => 'v1|386123456789|0',
                    'legacyItemId' => '386123456789',
                    'title' => 'ThinkPad T14 Gen 2 Occasion',
                    'condition' => 'Occasion',
                    'conditionId' => '3000',
                    'price' => [
                        'value' => '349.90',
                        'currency' => 'EUR',
                    ],
                    'itemWebUrl' => 'https://www.ebay.fr/itm/386123456789',
                    'image' => [
                        'imageUrl' => 'https://i.ebayimg.com/images/g/abc/s-l500.jpg',
                    ],
                    'shortDescription' => 'PC portable professionnel testé',
                    'conditionDescription' => 'Très bon état esthétique',
                    'itemCreationDate' => '2026-12-01T10:15:00.000Z',
                ],
                [
                    'itemId' => 'v1|386999888777|0',
                    'legacyItemId' => '386999888777',
                    'title' => 'ThinkPad T14 Neuf Scellé',
                    'condition' => 'Neuf',
                    'conditionId' => '1000',
                    'price' => [
                        'value' => '550.00',
                        'currency' => 'EUR',
                    ],
                    'itemWebUrl' => 'https://www.ebay.fr/itm/386999888777',
                ],
            ],
        ]);

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $tokenPayload, $searchPayload): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
            if (str_contains($url, '/identity/v1/oauth2/token')) {
                return new MockResponse($tokenPayload);
            }

            return new MockResponse($searchPayload);
        });

        $provider = $this->createProvider($httpClient);
        $results = $provider->search('thinkpad t14', 400.0, 10, ['min_price' => 100]);

        self::assertCount(2, $captured);
        self::assertSame('POST', $captured[0]['method']);
        self::assertSame('https://api.ebay.com/identity/v1/oauth2/token', $captured[0]['url']);
        $oauthHeaders = $this->normalizeHeaders($captured[0]['options']['headers'] ?? []);
        self::assertSame('Basic '.base64_encode('test-id:test-secret'), $oauthHeaders['authorization'] ?? null);
        self::assertStringContainsString('grant_type=client_credentials', (string) ($captured[0]['options']['body'] ?? ''));
        self::assertStringContainsString(rawurlencode('https://api.ebay.com/oauth/api_scope'), (string) ($captured[0]['options']['body'] ?? ''));

        self::assertSame('GET', $captured[1]['method']);
        self::assertStringStartsWith('https://api.ebay.com/buy/browse/v1/item_summary/search', $captured[1]['url']);
        $searchHeaders = $this->normalizeHeaders($captured[1]['options']['headers'] ?? []);
        self::assertSame('Bearer ebay-test-app-token', $searchHeaders['authorization'] ?? null);
        self::assertSame('EBAY_FR', $searchHeaders['x-ebay-c-marketplace-id'] ?? null);

        parse_str((string) parse_url($captured[1]['url'], \PHP_URL_QUERY), $query);
        self::assertSame('thinkpad t14', $query['q'] ?? null);
        $filter = (string) ($query['filter'] ?? '');
        self::assertStringContainsString('conditionIds:{2000|2010|2020|2030|2500|2750|3000|4000|5000|6000}', $filter);
        self::assertStringNotContainsString('1000', $filter);
        self::assertStringNotContainsString('1500', $filter);
        self::assertStringContainsString('buyingOptions:{FIXED_PRICE}', $filter);
        self::assertStringContainsString('deliveryCountry:FR,itemLocationRegion:EUROPEAN_UNION', $filter);
        self::assertStringContainsString('price:[100..600],priceCurrency:EUR', $filter);

        self::assertCount(1, $results);
        self::assertSame('386123456789', $results[0]->externalId);
        self::assertSame('ThinkPad T14 Gen 2 Occasion', $results[0]->title);
        self::assertSame(349.9, $results[0]->price);
        self::assertSame('Occasion', $results[0]->conditionState);
        self::assertSame(['https://i.ebayimg.com/images/g/abc/s-l500.jpg'], $results[0]->imageUrls);

        // Second search call must reuse the cached OAuth token (no second POST to oauth2/token)
        $provider->search('thinkpad t14', 400.0, 10, ['min_price' => 100]);
        self::assertCount(3, $captured);
        self::assertSame('GET', $captured[2]['method']);
    }

    public function testOptionNormalizationMapsAuctionsForPartsSortingAndFranceLocation(): void
    {
        $capturedUrls = [];
        $tokenPayload = (string) json_encode(['access_token' => 'tok-2', 'expires_in' => 7200]);
        $auctionPayload = (string) json_encode([
            'total' => 1,
            'itemSummaries' => [
                [
                    'itemId' => 'v1|998877665544|0',
                    'legacyItemId' => '998877665544',
                    'title' => 'Switch PoE Cisco Enchère',
                    'condition' => 'For parts or not working',
                    'conditionId' => '7000',
                    'currentBidPrice' => [
                        'value' => '42.50',
                        'currency' => 'EUR',
                    ],
                    'itemWebUrl' => 'https://www.ebay.fr/itm/998877665544',
                ],
            ],
        ]);

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls, $tokenPayload, $auctionPayload): MockResponse {
            $capturedUrls[] = $url;
            if (str_contains($url, '/identity/v1/oauth2/token')) {
                return new MockResponse($tokenPayload);
            }

            return new MockResponse($auctionPayload);
        });

        $provider = $this->createProvider($httpClient);
        $registry = new ListingProviderRegistry([$provider], 'ebay');
        $normalized = $registry->normalizeProviderOptions([
            'ebay' => [
                '_submitted' => '1',
                'sort' => 'newest',
                'listing_format' => 'all',
                'condition_scope' => 'used_only',
                'include_for_parts' => '1',
                'location_scope' => 'france',
            ],
        ], ['ebay']);

        $results = $provider->search('switch poe', 100.0, 10, $normalized['ebay']);

        self::assertCount(2, $capturedUrls);
        parse_str((string) parse_url($capturedUrls[1], \PHP_URL_QUERY), $query);

        self::assertSame('newlyListed', $query['sort'] ?? null);
        $filter = (string) ($query['filter'] ?? '');
        self::assertStringContainsString('buyingOptions:{FIXED_PRICE|AUCTION|BEST_OFFER}', $filter);
        self::assertStringContainsString('conditionIds:{2750|3000|4000|5000|6000|7000}', $filter);
        self::assertStringContainsString('deliveryCountry:FR,itemLocationCountry:FR', $filter);

        self::assertCount(1, $results);
        self::assertSame('998877665544', $results[0]->externalId);
        self::assertSame(42.5, $results[0]->price);
    }

    public function testFetchListingDetailsParsesDescriptionAspectsOutOfStockAndCooldownOn429(): void
    {
        $capturedUrls = [];
        $tokenPayload = (string) json_encode(['access_token' => 'tok-detail', 'expires_in' => 7200]);
        $itemPayload = (string) json_encode([
            'itemId' => 'v1|386123456789|0',
            'title' => 'ThinkPad T14 Gen 2',
            'brand' => 'Lenovo',
            'categoryPath' => 'Informatique|Ordinateurs portables',
            'condition' => 'Occasion',
            'conditionDescription' => 'Batterie 92%, vendu avec chargeur USB-C',
            'description' => '<p>PC portable <strong>testé</strong></p><br><div>16 Go RAM DDR4 &amp; SSD 512 Go</div>',
            'localizedAspects' => [
                ['name' => 'Marque', 'value' => 'Lenovo'],
                ['name' => 'RAM', 'value' => '16 Go'],
            ],
            'estimatedAvailabilities' => [
                ['estimatedAvailabilityStatus' => 'OUT_OF_STOCK', 'estimatedAvailableQuantity' => 0],
            ],
            'image' => ['imageUrl' => 'https://i.ebayimg.com/images/g/main/s-l1600.jpg'],
        ]);

        $provider = $this->createProvider(new MockHttpClient(function (string $method, string $url) use (&$capturedUrls, $tokenPayload, $itemPayload): MockResponse {
            $capturedUrls[] = $url;
            if (str_contains($url, '/identity/v1/oauth2/token')) {
                return new MockResponse($tokenPayload);
            }

            return new MockResponse($itemPayload);
        }));

        $details = $provider->fetchListingDetails('https://www.ebay.fr/itm/386123456789');

        self::assertNotNull($details);
        self::assertStringContainsString('/buy/browse/v1/item/get_item_by_legacy_id?legacy_item_id=386123456789', $capturedUrls[1]);
        self::assertTrue($details->isSoldOrUnavailable);
        self::assertSame('Lenovo', $details->brand);
        self::assertSame('Occasion', $details->conditionState);
        self::assertSame("PC portable testé\n16 Go RAM DDR4 & SSD 512 Go", $details->description);
        self::assertSame('16 Go', $details->attributes['RAM'] ?? null);
        self::assertSame('Batterie 92%, vendu avec chargeur USB-C', $details->attributes['État détaillé'] ?? null);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $rateLimitedProvider = $this->createProvider(new MockHttpClient([
            new MockResponse($tokenPayload),
            new MockResponse('{"errors":[{"errorId":2001,"message":"Too many requests"}]}', ['http_code' => 429]),
        ]), $health);

        self::assertSame([], $rateLimitedProvider->search('switch', 100.0, 10, []));
        self::assertTrue($health->isCoolingDown('ebay'));
    }

    public function testUnconfiguredCredentialsReturnEmptyOrMockGracefullyWithoutHttpCalls(): void
    {
        $httpCalls = 0;
        $httpClient = new MockHttpClient(function () use (&$httpCalls): MockResponse {
            ++$httpCalls;

            return new MockResponse('{}');
        });

        $emptyProvider = $this->createProvider($httpClient, null, '', '', false);
        self::assertFalse($emptyProvider->isConfigured());
        self::assertSame([], $emptyProvider->search('ram ddr5', 300.0, 10, []));
        self::assertNull($emptyProvider->fetchListingDetails('https://www.ebay.fr/itm/386123456789'));
        self::assertSame(0, $httpCalls);

        $mockFallbackProvider = $this->createProvider($httpClient, null, '', '', true);
        $fixtures = $mockFallbackProvider->search('ram ddr5', 300.0, 5, []);
        self::assertCount(5, $fixtures);
        self::assertSame(0, $httpCalls);
    }

    private function createProvider(
        MockHttpClient $httpClient,
        ?ProviderHealthService $health = null,
        string $clientId = 'test-id',
        string $clientSecret = 'test-secret',
        bool $fallbackToMock = false,
    ): EbayProvider {
        return new EbayProvider(
            httpClient: $httpClient,
            logger: new NullLogger(),
            mockListingProvider: new MockListingProvider(),
            decoder: new JsonEncoder(),
            cache: new ArrayAdapter(),
            clientId: $clientId,
            clientSecret: $clientSecret,
            apiBaseUrl: 'https://api.ebay.com',
            marketplaceId: 'EBAY_FR',
            fallbackToMock: $fallbackToMock,
            maxUnlimitedPages: 3,
            providerHealth: $health,
        );
    }

    /**
     * @param array<int|string, mixed> $headers
     *
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $key => $value) {
            if (\is_string($key) && \is_string($value)) {
                $normalized[strtolower($key)] = $value;
            } elseif (\is_string($value) && str_contains($value, ':')) {
                [$name, $val] = explode(':', $value, 2);
                $normalized[strtolower(trim($name))] = trim($val);
            }
        }

        return $normalized;
    }
}
