<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Provider\ListingProviderRegistry;
use App\Service\Provider\MockListingProvider;
use App\Service\Provider\ParuVenduProvider;
use App\Service\Provider\ProviderHealthService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class ParuVenduProviderTest extends TestCase
{
    public function testMonDebarrasQueryParamsParsingAndSkipsBrandNew(): void
    {
        $capturedUrls = [];
        $html = <<<'HTML'
<!doctype html><html><body>
  <div class="ergov3-annonce">
    <a href="/mondebarras/informatique/switch-netgear-WB170998877/">Switch Netgear 24 ports</a>
    <h3>Switch Netgear GS324 Occasion</h3>
    <div class="ergov3-priceannonce">55 €</div>
    <p>Parfait état de fonctionnement, câble inclus.</p>
    <img data-src="https://img.paruvendu.test/wb170.jpg" />
  </div>
  <div class="ergov3-annonce">
    <a href="/mondebarras/informatique/switch-neuf-WB170998878/">Switch Neuf</a>
    <h3>Switch Pro</h3>
    <div class="ergov3-priceannonce">120 €</div>
    <p>État : Neuf sous blister pro</p>
  </div>
</body></html>
HTML;

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$capturedUrls, $html): MockResponse {
            $capturedUrls[] = $url;

            return new MockResponse($html);
        });

        $provider = $this->createProvider($httpClient);
        $registry = new ListingProviderRegistry([$provider], 'paruvendu');
        $normalized = $registry->normalizeProviderOptions([
            'paruvendu' => [
                '_submitted' => '1',
                'sort' => 'price_asc',
                'owner_type' => 'private',
                'location' => '69001',
                'radius_km' => '40',
                'min_price' => '20',
                'exclude_sold' => '1',
            ],
        ], ['paruvendu']);

        $results = $provider->search('switch netgear', 80.0, 10, $normalized['paruvendu']);

        self::assertCount(1, $capturedUrls);
        parse_str((string) parse_url($capturedUrls[0], \PHP_URL_QUERY), $query);
        self::assertSame('switch netgear', $query['fulltext'] ?? null);
        self::assertSame('off', $query['codPro'] ?? null);
        self::assertSame('20', $query['px0'] ?? null);
        self::assertSame('120', $query['px1'] ?? null);
        self::assertSame('69001', $query['lo'] ?? null);
        self::assertSame('40', $query['ray'] ?? null);
        self::assertSame('prixAsc', $query['tri'] ?? null);

        self::assertCount(1, $results);
        self::assertSame('WB170998877', $results[0]->externalId);
        self::assertSame(55.0, $results[0]->price);
        self::assertSame('https://www.paruvendu.fr/mondebarras/informatique/switch-netgear-WB170998877/', $results[0]->url);
    }

    public function testParsesLiveDebarrasAnnonceTailwindCardWithA1KUrl(): void
    {
        $html = <<<'HTML'
<!doctype html><html><body>
  <div class="debarras-annonce border-1 bg-white p-4" data-id="1291294898">
    <div class="flex gap-4">
      <a href="https://www.paruvendu.fr/annonces/high-tech/corsair-cx650-atx-650w-passy-74190/1291294898A1KBMUMI000" title="CORSAIR CX650 ATX 650W Passy (74)">
        <img src="https://img.paruvendu.fr/media_ext/corsair.jpg" />
      </a>
      <a class="flex-1" href="https://www.paruvendu.fr/annonces/high-tech/corsair-cx650-atx-650w-passy-74190/1291294898A1KBMUMI000" title="CORSAIR CX650 ATX 650W Passy (74)">
        <div class="text-red border-red"><div>30 €</div></div>
        <p class="text-sm"><span class="font-semibold block">Corsair cx650 atx 650w</span> alimentation certifiée 80 plus bronze</p>
      </a>
    </div>
  </div>
</body></html>
HTML;

        $provider = $this->createProvider(new MockHttpClient([new MockResponse($html)]));
        $results = $provider->search('alimentation modulaire', 75.0, 10, []);

        self::assertCount(1, $results);
        self::assertSame('1291294898', $results[0]->externalId);
        self::assertSame('Corsair cx650 atx 650w', $results[0]->title);
        self::assertSame(30.0, $results[0]->price);
        self::assertSame('https://www.paruvendu.fr/annonces/high-tech/corsair-cx650-atx-650w-passy-74190/1291294898A1KBMUMI000', $results[0]->url);
        self::assertSame(['https://img.paruvendu.fr/media_ext/corsair.jpg'], $results[0]->imageUrls);
    }

    public function testFetchListingDetailsAndCooldown(): void
    {
        $detailHtml = '<!doctype html><html><body><div class="im12_txt_ann">Switch 24 ports gigabit parfait etat</div></body></html>';
        $provider = $this->createProvider(new MockHttpClient([new MockResponse($detailHtml)]));
        $details = $provider->fetchListingDetails('https://www.paruvendu.fr/mondebarras/informatique/switch-WB170998877/');

        self::assertNotNull($details);
        self::assertFalse($details->isSoldOrUnavailable);
        self::assertSame('Switch 24 ports gigabit parfait etat', $details->description);

        $health = new ProviderHealthService(new ArrayAdapter(), new NullLogger());
        $blocked = $this->createProvider(new MockHttpClient([new MockResponse('Blocked', ['http_code' => 429])]), $health);
        self::assertSame([], $blocked->search('switch', 80.0, 10, []));
        self::assertTrue($health->isCoolingDown('paruvendu'));
    }

    private function createProvider(MockHttpClient $httpClient, ?ProviderHealthService $health = null): ParuVenduProvider
    {
        return new ParuVenduProvider(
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
