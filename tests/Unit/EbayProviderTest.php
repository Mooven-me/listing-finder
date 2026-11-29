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
    public function testStrictlyLocksUsedRefurbishedConditionsBuyItNowDefaultAndDropsBrandNewCards(): void
    {
        $capturedUrls = [];
        $html = <<<'HTML'
<!doctype html><html><body>
<ul class="srp-results">
  <li class="s-item">
    <a class="s-item__link" href="https://www.ebay.fr/itm/123456">Shop on eBay</a>
    <h3 class="s-item__title">Shop on eBay</h3>
    <span class="s-item__price">20,00 EUR</span>
  </li>
  <li class="s-item">
    <a class="s-item__link" href="https://www.ebay.fr/itm/386123456789?hash=item1">Link</a>
    <h3 class="s-item__title">Nouvelle annonce ThinkPad T14 Gen 2 Occasion</h3>
    <span class="SECONDARY_INFO">Occasion</span>
    <span class="s-item__price">349,90 EUR</span>
    <img src="https://i.ebayimg.com/images/g/abc/s-l500.jpg" />
  </li>
  <li class="s-card">
    <a class="s-card__link" href="https://www.ebay.fr/itm/386999888777">Link</a>
    <h3 class="s-card__title">ThinkPad T14 Neuf Scellé Promoted</h3>
    <span class="s-card__subtitle">Neuf</span>
    <span class="s-card__price">899,00 EUR</span>
  </li>
</ul>
</body></html>
HTML;

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls, $html): MockResponse {
            $capturedUrls[] = $url;

            return new MockResponse($html);
        });

        $provider = $this->createProvider($httpClient);
        $results = $provider->search('thinkpad t14', 400.0, 10, ['min_price' => 100]);

        self::assertCount(1, $capturedUrls);
        parse_str((string) parse_url($capturedUrls[0], \PHP_URL_QUERY), $query);

        self::assertSame('thinkpad t14', $query['_nkw'] ?? null);
        self::assertSame('2000|2010|2020|2030|2500|3000', $query['LH_ItemCondition'] ?? null);
        self::assertStringNotContainsString('1000', (string) ($query['LH_ItemCondition'] ?? ''));
        self::assertSame('1', $query['LH_BIN'] ?? null);
        self::assertSame('100', $query['_udlo'] ?? null);
        self::assertSame('600', $query['_udhi'] ?? null);

        self::assertCount(1, $results);
        self::assertSame('386123456789', $results[0]->externalId);
        self::assertSame('ThinkPad T14 Gen 2 Occasion', $results[0]->title);
        self::assertSame(349.9, $results[0]->price);
        self::assertSame('Occasion', $results[0]->conditionState);
    }

    public function testOptionNormalizationAllowsAuctionsAndForPartsWithoutBrandNew(): void
    {
        $capturedUrls = [];
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls): MockResponse {
            $capturedUrls[] = $url;

            return new MockResponse('<!doctype html><html><body><ul class="srp-results"></ul></body></html>');
        });

        $provider = $this->createProvider($httpClient);
        $registry = new ListingProviderRegistry([$provider], 'ebay');
        $normalized = $registry->normalizeProviderOptions([
            'ebay' => [
                '_submitted' => '1',
                'listing_format' => 'all',
                'condition_scope' => 'used_only',
                'include_for_parts' => '1',
                'location_scope' => 'france',
            ],
        ], ['ebay']);

        $provider->search('switch poe', 100.0, 10, $normalized['ebay']);
        parse_str((string) parse_url($capturedUrls[0], \PHP_URL_QUERY), $query);

        self::assertArrayNotHasKey('LH_BIN', $query);
        self::assertSame('3000|7000', $query['LH_ItemCondition'] ?? null);
        self::assertSame('1', $query['LH_PrefLoc'] ?? null);
    }

    public function testFetchListingDetailsAndCooldown(): void
    {
        $detailHtml = <<<'HTML'
<!doctype html><html><body>
  <div>Cette vente est terminée</div>
  <div class="ux-labels-values">
    <div class="ux-labels-values__labels">Marque</div>
    <div class="ux-labels-values__values">Lenovo</div>
  </div>
  <div class="ux-labels-values">
    <div class="ux-labels-values__labels">État</div>
    <div class="ux-labels-values__values">Occasion</div>
  </div>
</body></html>
HTML;

        $provider = $this->createProvider(new MockHttpClient([new MockResponse($detailHtml)]));
        $details = $provider->fetchListingDetails('https://www.ebay.fr/itm/386123456789');

        self::assertNotNull($details);
        self::assertTrue($details->isSoldOrUnavailable);
        self::assertSame('Lenovo', $details->brand);
        self::assertSame('Occasion', $details->conditionState);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $blockedProvider = $this->createProvider(new MockHttpClient([
            new MockResponse('<html>Pardon Our Interruption /splashui/challenge</html>', ['http_code' => 200]),
        ]), $health);
        self::assertSame([], $blockedProvider->search('switch', 100.0, 10, []));
        self::assertTrue($health->isCoolingDown('ebay'));
    }

    private function createProvider(MockHttpClient $httpClient, ?ProviderHealthService $health = null): EbayProvider
    {
        return new EbayProvider(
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
