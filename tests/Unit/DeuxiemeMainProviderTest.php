<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Provider\DeuxiemeMainProvider;
use App\Service\Provider\ListingProviderRegistry;
use App\Service\Provider\MockListingProvider;
use App\Service\Provider\ProviderHealthService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class DeuxiemeMainProviderTest extends TestCase
{
    public function testParsesNextDataLocksSecondHandAndSkipsNewAndReserved(): void
    {
        $capturedUrls = [];
        $payload = [
            'props' => [
                'pageProps' => [
                    'searchRequestAndResponse' => [
                        'listings' => [
                            [
                                'itemId' => 'm2155001122',
                                'title' => 'GPU RTX 4060 Ti 16Go',
                                'description' => 'Utilisee 6 mois, boite complete.',
                                'priceInfo' => ['priceCents' => 32000, 'priceType' => 'FIXED'],
                                'vipUrl' => '/v/informatique/gpu-rtx-4060-ti-m2155001122',
                                'reserved' => false,
                                'attributes' => [['key' => 'condition', 'value' => 'Comme neuf']],
                                'pictures' => [['largeUrl' => 'https://img.2ememain.test/m2155.jpg']],
                            ],
                            [
                                'itemId' => 'm2155001123',
                                'title' => 'GPU Neuf Boutique',
                                'priceInfo' => ['priceCents' => 45000, 'priceType' => 'FIXED'],
                                'attributes' => [['key' => 'condition', 'value' => 'Neuf']],
                            ],
                            [
                                'itemId' => 'm2155001124',
                                'title' => 'GPU Reserve',
                                'priceInfo' => ['priceCents' => 28000, 'priceType' => 'RESERVED'],
                                'reserved' => true,
                                'attributes' => [['key' => 'condition', 'value' => 'Utilisé']],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $html = sprintf('<!doctype html><html><body><script id="__NEXT_DATA__" type="application/json">%s</script></body></html>', (string) json_encode($payload));

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls, $html): MockResponse {
            $capturedUrls[] = $url;

            return new MockResponse($html);
        });

        $provider = $this->createProvider($httpClient);
        $registry = new ListingProviderRegistry([$provider], '2ememain');
        $normalized = $registry->normalizeProviderOptions([
            '2ememain' => [
                '_submitted' => '1',
                'sort' => 'price_asc',
                'owner_type' => 'private',
                'allow_shipping' => '1',
                'exclude_sold' => '1',
                'min_price' => '200',
            ],
        ], ['2ememain']);

        $results = $provider->search('rtx 4060 ti', 350.0, 10, $normalized['2ememain']);

        self::assertCount(1, $capturedUrls);
        parse_str((string) parse_url($capturedUrls[0], \PHP_URL_QUERY), $query);
        self::assertSame(['condition:used', 'condition:refurbished', 'delivery:delivery'], $query['attributesByKey'] ?? null);
        self::assertSame('20000', $query['priceFrom'] ?? null);
        self::assertSame('52500', $query['priceTo'] ?? null);

        self::assertCount(1, $results);
        self::assertSame('m2155001122', $results[0]->externalId);
        self::assertSame(320.0, $results[0]->price);
        self::assertSame('Comme neuf', $results[0]->conditionState);
        self::assertSame('https://www.2ememain.be/v/informatique/gpu-rtx-4060-ti-m2155001122', $results[0]->url);
    }

    public function testUsesCanonicalLowercasePlusSlugForMultiPageCrawling(): void
    {
        $capturedUrls = [];
        $makePage = static function (int $start): string {
            $listings = [];
            for ($i = $start; $i < $start + 15; ++$i) {
                $listings[] = [
                    'itemId' => 'm'.$i,
                    'title' => 'PSU Modulaire #'.$i,
                    'priceInfo' => ['priceCents' => 5000, 'priceType' => 'FIXED'],
                    'vipUrl' => '/v/informatique/psu-'.$i,
                    'reserved' => false,
                ];
            }

            return sprintf(
                '<!doctype html><html><body><script id="__NEXT_DATA__" type="application/json">%s</script></body></html>',
                (string) json_encode(['props' => ['pageProps' => ['searchRequestAndResponse' => ['listings' => $listings]]]]),
            );
        };

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls, $makePage): MockResponse {
            $capturedUrls[] = $url;
            if (1 === \count($capturedUrls)) {
                return new MockResponse($makePage(1));
            }

            return new MockResponse(sprintf(
                '<!doctype html><html><body><script id="__NEXT_DATA__" type="application/json">%s</script></body></html>',
                (string) json_encode(['props' => ['pageProps' => ['searchRequestAndResponse' => ['listings' => []]]]]),
            ));
        });

        $provider = $this->createProvider($httpClient);
        $results = $provider->search("Bloc d'alimentation 1000W", 75.0, null, []);

        self::assertCount(2, $capturedUrls);
        self::assertStringContainsString("/q/bloc+d'alimentation+1000w/?", $capturedUrls[0]);
        self::assertStringContainsString("/q/bloc+d'alimentation+1000w/p/2/?", $capturedUrls[1]);
        self::assertCount(15, $results);
    }

    public function testFetchListingDetailsAndCooldown(): void
    {
        $detailPayload = [
            'props' => [
                'pageProps' => [
                    'listing' => [
                        'description' => 'Carte graphique 16Go VRAM en excellent etat.',
                        'reserved' => true,
                        'attributes' => [['key' => 'condition', 'value' => 'Utilisé']],
                    ],
                ],
            ],
        ];
        $detailHtml = sprintf('<!doctype html><html><body><script id="__NEXT_DATA__" type="application/json">%s</script></body></html>', (string) json_encode($detailPayload));

        $provider = $this->createProvider(new MockHttpClient([new MockResponse($detailHtml)]));
        $details = $provider->fetchListingDetails('https://www.2ememain.be/v/informatique/gpu-rtx-4060-ti-m2155001122');

        self::assertNotNull($details);
        self::assertTrue($details->isSoldOrUnavailable);
        self::assertSame('Utilisé', $details->conditionState);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $blocked = $this->createProvider(new MockHttpClient([new MockResponse('Forbidden', ['http_code' => 403])]), $health);
        self::assertSame([], $blocked->search('rtx 4060', 350.0, 10, []));
        self::assertTrue($health->isCoolingDown('2ememain'));
    }

    private function createProvider(MockHttpClient $httpClient, ?ProviderHealthService $health = null): DeuxiemeMainProvider
    {
        return new DeuxiemeMainProvider(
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
