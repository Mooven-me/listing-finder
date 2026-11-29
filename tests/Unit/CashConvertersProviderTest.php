<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Provider\CashConvertersProvider;
use App\Service\Provider\ListingProviderRegistry;
use App\Service\Provider\MockListingProvider;
use App\Service\Provider\ProviderHealthService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class CashConvertersProviderTest extends TestCase
{
    public function testDiscoversAlgoliaConfigAndQueriesTestedPreOwnedHits(): void
    {
        $captured = [];
        $homeHtml = '<!doctype html><html><script>window.__ALGOLIA__={"applicationId":"ABCD1234EF","searchApiKey":"0123456789abcdef0123456789abcdef","indexName":"prod_cashconverters_fr"};</script></html>';
        $algoliaResponse = (string) json_encode([
            'nbPages' => 1,
            'hits' => [
                [
                    'objectID' => 'cc-5501',
                    'name' => 'Perceuse Makita DDF482 + 2 Batteries',
                    'price' => 119.99,
                    'url' => '/bricolage/perceuse-makita-cc-5501',
                    'condition' => 'Très bon état',
                    'description' => 'Testé en magasin, garantie 2 ans.',
                    'image_url' => 'https://img.cashconverters.test/5501.jpg',
                    'in_stock' => true,
                ],
                [
                    'objectID' => 'cc-5502',
                    'name' => 'Perceuse Hors Stock',
                    'price' => 89.0,
                    'url' => '/bricolage/perceuse-cc-5502',
                    'condition' => 'Très bon état',
                    'in_stock' => false,
                ],
            ],
        ]);

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $homeHtml, $algoliaResponse): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
            if (str_contains($url, 'algolia.net')) {
                return new MockResponse($algoliaResponse);
            }

            return new MockResponse($homeHtml);
        });

        $provider = $this->createProvider($httpClient);
        $registry = new ListingProviderRegistry([$provider], 'cashconverters');
        $normalized = $registry->normalizeProviderOptions([
            'cashconverters' => [
                '_submitted' => '1',
                'sort' => 'price_asc',
                'min_condition' => 'very_good_plus',
                'exclude_sold' => '1',
                'min_price' => '50',
            ],
        ], ['cashconverters']);

        $results = $provider->search('perceuse makita', 150.0, 10, $normalized['cashconverters']);

        self::assertCount(2, $captured);
        self::assertSame('POST', $captured[1]['method']);
        self::assertStringContainsString('abcd1234ef-dsn.algolia.net/1/indexes/prod_cashconverters_fr/query', $captured[1]['url']);

        self::assertCount(1, $results);
        self::assertSame('cc-5501', $results[0]->externalId);
        self::assertSame(119.99, $results[0]->price);
        self::assertSame('Très bon état', $results[0]->conditionState);
        self::assertSame('https://www.cashconverters.fr/bricolage/perceuse-makita-cc-5501', $results[0]->url);
    }

    public function testDiscoversAlgoliaWrapperDataAttributesAndParsesLiveHitSchema(): void
    {
        $captured = [];
        $searchPageHtml = '<!doctype html><html><body><section class="results-section" algolia-wrapper="alimentation" data-application-id="ENDBC5DX1G" data-api-admin-key="51eaaa4c470d8b1543b5d4de450896a2" data-index-name="cce_aws_prod_fr"></section></body></html>';
        $algoliaResponse = (string) json_encode([
            'nbPages' => 1,
            'hits' => [
                [
                    'objectID' => 'TRADEINVADERS-299000C',
                    'label' => 'Alimentation secteur 650W',
                    'slug' => 'alimentation-secteur-650w-25429312',
                    'price' => 29.99,
                    'nbOffer' => 1,
                    'image1' => 'https://assets.cashconverters.fr/TRADEINVADERS-299000C_1.jpeg',
                ],
                [
                    'objectID' => 'OUT-OF-STOCK',
                    'label' => 'Alimentation Indisponible',
                    'slug' => 'alimentation-indisponible-111',
                    'price' => 19.99,
                    'nbOffer' => 0,
                ],
            ],
        ]);

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$captured, $searchPageHtml, $algoliaResponse): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url];
            if (str_contains($url, 'algolia.net')) {
                return new MockResponse($algoliaResponse);
            }

            return new MockResponse($searchPageHtml);
        });

        $provider = $this->createProvider($httpClient);
        $results = $provider->search('alimentation', 75.0, 10, []);

        self::assertCount(2, $captured);
        self::assertStringContainsString('/p/search', $captured[0]['url']);
        self::assertStringContainsString('endbc5dx1g-dsn.algolia.net/1/indexes/cce_aws_prod_fr/query', $captured[1]['url']);
        self::assertCount(1, $results);
        self::assertSame('TRADEINVADERS-299000C', $results[0]->externalId);
        self::assertSame('Alimentation secteur 650W', $results[0]->title);
        self::assertSame(29.99, $results[0]->price);
        self::assertSame('https://www.cashconverters.fr/product/alimentation-secteur-650w-25429312', $results[0]->url);
        self::assertSame(['https://assets.cashconverters.fr/TRADEINVADERS-299000C_1.jpeg'], $results[0]->imageUrls);
    }

    public function testHtmlJsonLdFallbackFetchDetailsAndCooldown(): void
    {
        $searchHtml = '<!doctype html><html><body><script type="application/ld+json">{"@type":"Product","sku":"SKU-99","name":"PS5 Slim Occasion","url":"https://www.cashconverters.fr/gaming/ps5-99","offers":{"price":"359.00","availability":"https://schema.org/InStock"}}</script></body></html>';
        $detailHtml = '<!doctype html><html><body><script type="application/ld+json">{"@type":"Product","description":"Console PS5 testee 24 mois garantie","brand":{"name":"Sony"},"offers":{"availability":"https://schema.org/OutOfStock"}}</script></body></html>';

        $provider = $this->createProvider(new MockHttpClient([
            new MockResponse('<!doctype html><html><body>No algolia keys here</body></html>'),
            new MockResponse($searchHtml),
            new MockResponse($detailHtml),
        ]));

        $results = $provider->search('ps5', 400.0, 10, []);
        self::assertCount(1, $results);
        self::assertSame('SKU-99', $results[0]->externalId);

        $details = $provider->fetchListingDetails($results[0]->url);
        self::assertNotNull($details);
        self::assertTrue($details->isSoldOrUnavailable);
        self::assertSame('Sony', $details->brand);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $blocked = $this->createProvider(new MockHttpClient([new MockResponse('Forbidden', ['http_code' => 403])]), $health);
        self::assertSame([], $blocked->search('ps5', 400.0, 10, []));
        self::assertTrue($health->isCoolingDown('cashconverters'));
    }

    private function createProvider(MockHttpClient $httpClient, ?ProviderHealthService $health = null): CashConvertersProvider
    {
        return new CashConvertersProvider(
            httpClient: $httpClient,
            logger: new NullLogger(),
            mockListingProvider: new MockListingProvider(),
            decoder: new JsonEncoder(),
            cache: new ArrayAdapter(),
            fallbackToMock: false,
            maxUnlimitedPages: 3,
            providerHealth: $health,
        );
    }
}
