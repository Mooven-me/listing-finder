<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Provider\LabelEmmausProvider;
use App\Service\Provider\ListingProviderRegistry;
use App\Service\Provider\MockListingProvider;
use App\Service\Provider\ProviderHealthService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class LabelEmmausProviderTest extends TestCase
{
    public function testSearchParsesCardsRespectsPriceAndConditionAndSkipsSold(): void
    {
        $capturedUrls = [];
        $html = <<<'HTML'
<!doctype html><html><body>
  <article class="product-card">
    <a href="/fr/appareil-photo-canon-ae1-884512/">Appareil photo Canon AE-1</a>
    <h3>Appareil photo argentique Canon AE-1</h3>
    <span class="price">95,00 €</span>
    <span>Très bon état</span>
    <img src="https://www.label-emmaus.co/media/ae1.jpg" />
  </article>
  <article class="product-card">
    <a href="/fr/appareil-photo-epuise-884513/">Appareil Epuisé</a>
    <h3>Canon Epuisé</h3>
    <span class="price">40,00 €</span>
    <span>Épuisé</span>
  </article>
</body></html>
HTML;

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls, $html): MockResponse {
            $capturedUrls[] = $url;

            return new MockResponse($html);
        });

        $provider = $this->createProvider($httpClient);
        $registry = new ListingProviderRegistry([$provider], 'labelemmaus');
        $normalized = $registry->normalizeProviderOptions([
            'labelemmaus' => [
                '_submitted' => '1',
                'sort' => 'newest',
                'condition_filter' => 'very_good_plus',
                'exclude_sold' => '1',
                'min_price' => '30',
            ],
        ], ['labelemmaus']);

        $results = $provider->search('canon ae-1', 120.0, 10, $normalized['labelemmaus']);

        self::assertCount(1, $capturedUrls);
        self::assertStringContainsString('/fr/catalogue/', $capturedUrls[0]);
        parse_str((string) parse_url($capturedUrls[0], \PHP_URL_QUERY), $query);
        self::assertSame('canon ae-1', $query['q'] ?? null);
        self::assertSame('recent', $query['tri'] ?? null);
        self::assertSame('30', $query['price_min'] ?? null);
        self::assertSame('180', $query['price_max'] ?? null);

        self::assertCount(1, $results);
        self::assertSame('884512', $results[0]->externalId);
        self::assertSame(95.0, $results[0]->price);
        self::assertSame('Très bon état', $results[0]->conditionState);
    }

    public function testParsesLiveCatalogueCardWithDataIdAndGa4Item(): void
    {
        $html = <<<'HTML'
<!doctype html><html><body>
  <div class="product-card catalogue-card" data-id="35266299" data-ga4-item='{"item_id": "35266299", "price": 18.5, "item_merchant": "Web Solidarité"}'>
    <div class="product-image-wrapper">
      <a href="/fr/cable-dalimentation-35266299/" title="Câble d'alimentation" data-offer_id="35266299">
        <img src="/media/ext/500x500/img.webp" />
      </a>
    </div>
    <div class="product-description-wrapper">
      <a href="/fr/cable-dalimentation-35266299/" title="Câble d'alimentation" data-offer_id="35266299">
        <p class="product-title body1">Alimentation PC 500W</p>
      </a>
      <p class="product-price-wrapper"><span class="h2 product-price-default-color">18,50 €</span></p>
      <a href="/fr/cable-dalimentation-35266299/#book-modal">Plusieurs vendeurs</a>
    </div>
  </div>
</body></html>
HTML;

        $provider = $this->createProvider(new MockHttpClient([new MockResponse($html)]));
        $results = $provider->search('alimentation', 50.0, 10, []);

        self::assertCount(1, $results);
        self::assertSame('35266299', $results[0]->externalId);
        self::assertSame('Alimentation PC 500W', $results[0]->title);
        self::assertSame(18.5, $results[0]->price);
        self::assertSame('https://www.label-emmaus.co/fr/cable-dalimentation-35266299/', $results[0]->url);
        self::assertSame(['https://www.label-emmaus.co/media/ext/500x500/img.webp'], $results[0]->imageUrls);
    }

    public function testFetchListingDetailsAndCooldown(): void
    {
        $detailHtml = '<!doctype html><html><body><script type="application/ld+json">{"@type":"Product","description":"Appareil argentique verifie par Emmaus Defi.","brand":{"name":"Canon"},"offers":{"availability":"https://schema.org/InStock","itemCondition":"https://schema.org/UsedCondition","seller":{"name":"Emmaüs Défi"}}}</script></body></html>';
        $provider = $this->createProvider(new MockHttpClient([new MockResponse($detailHtml)]));
        $details = $provider->fetchListingDetails('https://www.label-emmaus.co/fr/appareil-photo-canon-ae1-884512/');

        self::assertNotNull($details);
        self::assertFalse($details->isSoldOrUnavailable);
        self::assertSame('Canon', $details->brand);
        self::assertSame('Emmaüs Défi', $details->attributes['Boutique'] ?? null);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $blocked = $this->createProvider(new MockHttpClient([new MockResponse('Forbidden', ['http_code' => 403])]), $health);
        self::assertSame([], $blocked->search('canon', 100.0, 10, []));
        self::assertTrue($health->isCoolingDown('labelemmaus'));
    }

    private function createProvider(MockHttpClient $httpClient, ?ProviderHealthService $health = null): LabelEmmausProvider
    {
        return new LabelEmmausProvider(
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
