<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Provider\FrenchGeocoderService;
use App\Service\Provider\ListingProviderRegistry;
use App\Service\Provider\MockListingProvider;
use App\Service\Provider\ProviderHealthService;
use App\Service\Provider\WallapopProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class WallapopProviderTest extends TestCase
{
    public function testApiSearchUsesDeviceHeaderGeocoderSkipsSoldAndCommercialNew(): void
    {
        $captured = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured[] = ['url' => $url, 'options' => $options];

            if (str_contains($url, 'api-adresse.data.gouv.fr')) {
                return new MockResponse((string) json_encode([
                    'features' => [[
                        'geometry' => ['coordinates' => [1.4442, 43.6047]],
                        'properties' => ['city' => 'Toulouse', 'postcode' => '31000'],
                    ]],
                ]));
            }

            return new MockResponse((string) json_encode([
                'data' => [
                    'section' => [
                        'payload' => [
                            'items' => [
                                [
                                    'id' => 'wp-101',
                                    'title' => 'Nintendo Switch OLED',
                                    'description' => 'Tres bon etat avec dock',
                                    'price' => ['amount' => 195.0, 'currency' => 'EUR'],
                                    'web_slug' => 'nintendo-switch-oled-wp-101',
                                    'condition' => 'as_good_as_new',
                                    'reserved' => ['flag' => false],
                                    'sold' => ['flag' => false],
                                    'shipping' => ['item_is_shippable' => true],
                                    'images' => [['urls' => ['medium' => 'https://cdn.wallapop.test/101.jpg']]],
                                ],
                                [
                                    'id' => 'wp-102',
                                    'title' => 'Switch Vendue',
                                    'price' => ['amount' => 150.0, 'currency' => 'EUR'],
                                    'web_slug' => 'switch-vendue-wp-102',
                                    'condition' => 'good',
                                    'reserved' => ['flag' => true],
                                    'shipping' => ['item_is_shippable' => true],
                                ],
                                [
                                    'id' => 'wp-103',
                                    'title' => 'Switch Pro Neuf',
                                    'price' => ['amount' => 310.0, 'currency' => 'EUR'],
                                    'web_slug' => 'switch-pro-wp-103',
                                    'condition' => 'new',
                                    'user' => ['type' => 'professional'],
                                    'shipping' => ['item_is_shippable' => true],
                                ],
                            ],
                        ],
                    ],
                ],
            ]));
        });

        $provider = $this->createProvider($httpClient);
        $registry = new ListingProviderRegistry([$provider], 'wallapop');
        $normalized = $registry->normalizeProviderOptions([
            'wallapop' => [
                '_submitted' => '1',
                'sort' => 'newest',
                'shippable_only' => '1',
                'exclude_sold' => '1',
                'location' => 'Toulouse',
                'radius_km' => '80',
                'min_price' => '100',
            ],
        ], ['wallapop']);

        $results = $provider->search('nintendo switch', 220.0, 10, $normalized['wallapop']);

        self::assertCount(2, $captured);
        parse_str((string) parse_url($captured[1]['url'], \PHP_URL_QUERY), $query);
        self::assertSame('43.6047', $query['latitude'] ?? null);
        self::assertSame('1.4442', $query['longitude'] ?? null);
        self::assertSame('80', $query['distance_in_km'] ?? null);
        self::assertSame('100', $query['min_sale_price'] ?? null);
        self::assertSame('330', $query['max_sale_price'] ?? null);

        $headers = $captured[1]['options']['normalized_headers'] ?? [];
        self::assertArrayHasKey('x-deviceos', $headers);

        self::assertCount(1, $results);
        self::assertSame('wp-101', $results[0]->externalId);
        self::assertSame('Comme neuf', $results[0]->conditionState);
        self::assertSame('https://fr.wallapop.com/item/nintendo-switch-oled-wp-101', $results[0]->url);
    }

    public function testFollowsNextPageTokenWhenInitialBootstrapStepIsEmptyAndUsesNewestNationwide(): void
    {
        $capturedUrls = [];
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls): MockResponse {
            $capturedUrls[] = $url;

            if (1 === \count($capturedUrls)) {
                return new MockResponse((string) json_encode([
                    'data' => [
                        'section' => [
                            'type' => 'organic_search_results',
                            'payload' => ['items' => []],
                        ],
                    ],
                    'meta' => ['next_page' => 'jwt-step-2-token'],
                ]));
            }

            return new MockResponse((string) json_encode([
                'data' => [
                    'section' => [
                        'type' => 'organic_search_results',
                        'payload' => [
                            'items' => [
                                [
                                    'id' => 'wp-900',
                                    'title' => 'Corsair RM1000x PSU 1000W',
                                    'price' => ['amount' => 75.0, 'currency' => 'EUR'],
                                    'web_slug' => 'corsair-rm1000x-wp-900',
                                    'condition' => 'good',
                                    'shipping' => ['item_is_shippable' => true],
                                ],
                            ],
                        ],
                    ],
                ],
                'meta' => ['next_page' => null],
            ]));
        });

        $provider = $this->createProvider($httpClient);
        $results = $provider->search('PSU 1000W', 80.0, 10, []);

        self::assertCount(2, $capturedUrls);
        parse_str((string) parse_url($capturedUrls[0], \PHP_URL_QUERY), $q1);
        parse_str((string) parse_url($capturedUrls[1], \PHP_URL_QUERY), $q2);
        self::assertSame('newest', $q1['order_by'] ?? null);
        self::assertSame(['next_page' => 'jwt-step-2-token'], $q2);

        self::assertCount(1, $results);
        self::assertSame('wp-900', $results[0]->externalId);
        self::assertSame(75.0, $results[0]->price);
    }

    public function testFetchListingDetailsAndCooldown(): void
    {
        $nextHtml = sprintf(
            '<!doctype html><html><body><script id="__NEXT_DATA__" type="application/json">%s</script></body></html>',
            (string) json_encode([
                'props' => [
                    'pageProps' => [
                        'item' => [
                            'description' => 'Complet avec boite et facture',
                            'brand' => 'Nintendo',
                            'condition' => 'good',
                            'flags' => ['sold' => true],
                        ],
                    ],
                ],
            ]),
        );

        $provider = $this->createProvider(new MockHttpClient([new MockResponse($nextHtml)]));
        $details = $provider->fetchListingDetails('https://fr.wallapop.com/item/nintendo-switch-oled-wp-101');

        self::assertNotNull($details);
        self::assertTrue($details->isSoldOrUnavailable);
        self::assertSame('Nintendo', $details->brand);
        self::assertSame('Bon état', $details->conditionState);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $blockedProvider = $this->createProvider(new MockHttpClient([
            new MockResponse('Forbidden', ['http_code' => 403]),
        ]), $health);
        self::assertSame([], $blockedProvider->search('switch', 200.0, 10, []));
        self::assertTrue($health->isCoolingDown('wallapop'));
    }

    private function createProvider(MockHttpClient $httpClient, ?ProviderHealthService $health = null): WallapopProvider
    {
        return new WallapopProvider(
            httpClient: $httpClient,
            logger: new NullLogger(),
            mockListingProvider: new MockListingProvider(),
            decoder: new JsonEncoder(),
            geocoder: new FrenchGeocoderService($httpClient, new ArrayAdapter(), new NullLogger()),
            fallbackToMock: false,
            maxUnlimitedPages: 3,
            providerHealth: $health,
        );
    }
}
