<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Provider\BackMarketProvider;
use App\Service\Provider\ListingProviderRegistry;
use App\Service\Provider\MockListingProvider;
use App\Service\Provider\ProviderHealthService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class BackMarketProviderTest extends TestCase
{
    public function testOptionDefinitionsAndNormalization(): void
    {
        $provider = $this->createProvider(new MockHttpClient());
        $names = array_map(static fn ($d): string => $d->name, $provider->getOptionDefinitions());

        self::assertContains('sort', $names);
        self::assertContains('grade', $names);
        self::assertContains('exclude_sold', $names);
        self::assertContains('min_price', $names);

        $registry = new ListingProviderRegistry([$provider], 'backmarket');
        $normalized = $registry->normalizeProviderOptions([
            'backmarket' => [
                '_submitted' => '1',
                'sort' => 'price_asc',
                'grade' => 'mint',
                'min_price' => '50',
            ],
        ], ['backmarket']);

        self::assertSame('price_asc', $normalized['backmarket']['sort']);
        self::assertSame('mint', $normalized['backmarket']['grade']);
        self::assertFalse($normalized['backmarket']['exclude_sold']);
        self::assertSame(50.0, $normalized['backmarket']['min_price']);
    }

    public function testParsesJsonLdAggregateOfferLowPriceCanonicalUuidAndSkipsOutOfStock(): void
    {
        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'item' => [
                        '@type' => 'Product',
                        'name' => 'Sony WH-1000XM4 Noir - Parfait état',
                        'url' => 'https://www.backmarket.fr/fr-fr/p/sony-wh-1000xm4/11111111-2222-3333-4444-555555555555?l=10',
                        'image' => 'https://img.backmarket.test/xm4.jpg',
                        'offers' => [
                            '@type' => 'AggregateOffer',
                            'lowPrice' => '139.90',
                            'priceCurrency' => 'EUR',
                            'availability' => 'https://schema.org/InStock',
                        ],
                    ],
                ],
                [
                    '@type' => 'ListItem',
                    'item' => [
                        '@type' => 'Product',
                        'name' => 'Sony WH-1000XM4 Epuisé',
                        'url' => 'https://www.backmarket.fr/fr-fr/p/sony-wh-1000xm4/aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
                        'offers' => [
                            '@type' => 'Offer',
                            'price' => '119.00',
                            'availability' => 'https://schema.org/OutOfStock',
                        ],
                    ],
                ],
            ],
        ];

        $html = sprintf('<!doctype html><html><body><script type="application/ld+json">%s</script></body></html>', (string) json_encode($jsonLd));
        $provider = $this->createProvider(new MockHttpClient([new MockResponse($html)]));

        $results = $provider->search('sony wh-1000xm4', 150.0, 10, ['grade' => 'mint']);

        self::assertCount(1, $results);
        self::assertSame('11111111-2222-3333-4444-555555555555', $results[0]->externalId);
        self::assertSame(139.9, $results[0]->price);
        self::assertSame('Parfait état', $results[0]->conditionState);
        self::assertSame('https://img.backmarket.test/xm4.jpg', $results[0]->imageUrls[0]);
    }

    public function testParsesNextDataHydrationAndFetchListingDetailsAndCooldown(): void
    {
        $nextPayload = [
            'props' => [
                'pageProps' => [
                    'products' => [
                        [
                            'id' => '99999999-aaaa-bbbb-cccc-111111111111',
                            'title' => 'iPhone 13 128 Go Minuit',
                            'url' => '/fr-fr/p/iphone-13/99999999-aaaa-bbbb-cccc-111111111111',
                            'minPrice' => ['amount' => 289.0],
                            'grade' => 'Très bon état',
                            'imageUrl' => 'https://img.backmarket.test/ip13.jpg',
                            'inStock' => true,
                        ],
                    ],
                ],
            ],
        ];
        $html = sprintf('<!doctype html><html><body><script id="__NEXT_DATA__" type="application/json">%s</script></body></html>', (string) json_encode($nextPayload));
        $detailHtml = '<!doctype html><html><body><script type="application/ld+json">{"@type":"Product","description":"Smartphone reconditionné testé 25 points.","brand":{"name":"Apple"},"offers":{"availability":"https://schema.org/OutOfStock"}}</script></body></html>';

        $provider = $this->createProvider(new MockHttpClient([
            new MockResponse($html),
            new MockResponse($detailHtml),
        ]));

        $results = $provider->search('iphone 13', 300.0, 10, []);
        self::assertCount(1, $results);
        self::assertSame('99999999-aaaa-bbbb-cccc-111111111111', $results[0]->externalId);
        self::assertSame(289.0, $results[0]->price);
        self::assertSame('Très bon état', $results[0]->conditionState);

        $details = $provider->fetchListingDetails($results[0]->url);
        self::assertNotNull($details);
        self::assertSame('Apple', $details->brand);
        self::assertTrue($details->isSoldOrUnavailable);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $blockedProvider = $this->createProvider(new MockHttpClient([
            new MockResponse('<html>DataDome captcha</html>', ['http_code' => 403]),
        ]), $health);
        self::assertSame([], $blockedProvider->search('iphone 13', 300.0, 10, []));
        self::assertTrue($health->isCoolingDown('backmarket'));
    }

    private function createProvider(MockHttpClient $httpClient, ?ProviderHealthService $health = null): BackMarketProvider
    {
        return new BackMarketProvider(
            httpClient: $httpClient,
            logger: new NullLogger(),
            mockListingProvider: new MockListingProvider(),
            decoder: new JsonEncoder(),
            fallbackToMock: false,
            maxUnlimitedPages: 3,
            providerHealth: $health,
        );
    }
}
