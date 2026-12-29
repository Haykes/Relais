<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\CatalogueEntry;
use App\Erp\CatalogueOverview;
use App\Erp\CatalogueReader;
use App\Erp\CatalogueReadModel;
use App\Erp\Client;
use App\Erp\Product;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class CatalogueOverviewTest extends TestCase
{
    private function overview(CatalogueReader $erp): CatalogueOverview
    {
        $catalogue = $this->createStub(CatalogueReadModel::class);
        $catalogue->method('latestProducts')->willReturn([[
            'version' => 28,
            'batch' => 4,
            'state' => 'done',
            'expected' => new Product('001', 'Lampe', 'Bureau', '12.30', 5),
        ]]);
        $catalogue->method('recentBatches')->willReturn([]);
        $catalogue->method('serviceStatus')->willReturn(['consumer' => true]);

        return new CatalogueOverview($catalogue, $erp);
    }

    public function testAnImportFinishingDuringRefreshCannotPairANewVersionWithAnOldCategory(): void
    {
        $old = new Product('001', 'Lampe', 'Bureau', '12.30', 5);
        $new = new Product('001', 'Lampe', 'Maison', '12.30', 5);
        $current = new CatalogueEntry($old, 27);
        $catalogue = $this->createStub(CatalogueReadModel::class);
        $catalogue->method('latestProducts')->willReturnCallback(static function () use (&$current): \Generator {
            // Match the database cursor, which starts reading on the first iteration.
            yield ['version' => $current->version, 'batch' => 4, 'state' => 'done', 'expected' => $current->product];
        });
        $erp = $this->createStub(CatalogueReader::class);
        $erp->method('products')->willReturnCallback(static function () use (&$current, $new): array {
            $snapshot = $current;
            // A delivery changes the category while the HTTP request is in flight. Stock stays
            // the same.
            $current = new CatalogueEntry($new, 28);

            return ['001' => $snapshot];
        });

        $item = (new CatalogueOverview($catalogue, $erp))->build()['items'][0];
        self::assertSame(27, $item['version']);
        self::assertSame('Bureau', $item['actual']['category'] ?? null);
        self::assertSame(28, $current->version);
    }

    public function testTheComparisonExcludesVersionMetadataAndPreservesZeroStock(): void
    {
        $erp = $this->createStub(CatalogueReader::class);
        $product = new Product('001', 'Lampe', 'Bureau', '12.30', 0);
        $erp->method('products')->willReturn(['001' => new CatalogueEntry($product, 27)]);

        $overview = $this->overview($erp)->build();
        self::assertTrue($overview['online']);
        self::assertCount(1, $overview['items']);
        $item = $overview['items'][0];
        self::assertSame(['stock'], $item['diff']);
        self::assertNotNull($item['actual']);
        self::assertSame(0, $item['actual']['stock']);
        self::assertSame(27, $item['actual']['version']);
        self::assertSame(28, $item['version']);
    }

    public function testAnEmptyErpConfirmsTheProductIsMissing(): void
    {
        $erp = $this->createStub(CatalogueReader::class);
        $erp->method('products')->willReturn([]);

        $overview = $this->overview($erp)->build();
        self::assertTrue($overview['online']);
        self::assertNull($overview['items'][0]['actual']);
        self::assertSame(['sku', 'name', 'category', 'price', 'stock'], $overview['items'][0]['diff']);
    }

    public function testTheOverviewKeepsEveryRowEvenWhenPagesReuseTheirIndexes(): void
    {
        $catalogue = $this->createStub(CatalogueReadModel::class);
        $catalogue->method('latestProducts')->willReturnCallback(static function (): \Generator {
            foreach (['0', '001'] as $sku) {
                $product = new Product($sku, 'Lampe', 'Bureau', '12.30', 5);
                yield 0 => ['version' => 28, 'batch' => 4, 'state' => 'done', 'expected' => $product];
            }
        });
        $erp = $this->createStub(CatalogueReader::class);
        $product = new Product('0', 'Lampe', 'Bureau', '12.30', 5);
        $erp->method('products')->willReturn(['0' => new CatalogueEntry($product, 28)]);

        $items = (new CatalogueOverview($catalogue, $erp))->build()['items'];
        self::assertCount(2, $items);
        self::assertSame([], $items[0]['diff']);
        self::assertSame('001', $items[1]['expected']['sku']);
        self::assertNull($items[1]['actual']);
    }

    public function testAPartialCatalogueCannotMakeAnArticleLookMissing(): void
    {
        $response = new JsonMockResponse([], ['http_code' => 206]);
        $erp = new Client(new MockHttpClient($response));

        $overview = $this->overview($erp)->build();
        self::assertFalse($overview['online']);
        self::assertSame('001', $overview['items'][0]['expected']['sku'] ?? null);
        self::assertSame([], $overview['items'][0]['diff']);
    }

    public function testAnUnavailableErpKeepsLocalDataWithoutReportingFalseDifferences(): void
    {
        $erp = $this->createStub(CatalogueReader::class);
        $erp->method('products')->willThrowException(new \UnexpectedValueException('Réponse illisible.'));

        $overview = $this->overview($erp)->build();
        self::assertFalse($overview['online']);
        self::assertSame(['consumer' => true], $overview['services']);
        self::assertSame(5, $overview['items'][0]['expected']['stock']);
        self::assertSame([], $overview['items'][0]['diff']);
    }
}
