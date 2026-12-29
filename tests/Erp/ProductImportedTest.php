<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\DeliveryMismatch;
use App\Erp\ProductFactory;
use App\Erp\ProductImported;
use PHPUnit\Framework\TestCase;

final class ProductImportedTest extends TestCase
{
    private const PRODUCT = ['sku' => '001', 'name' => 'Lampe', 'category' => '', 'price' => '9.50', 'stock' => 0];

    public function testReplaysLegacyPayloadAfterJsonbReordersTheFields(): void
    {
        $message = ProductImported::fromPayload(['id' => 17, 'product' => array_reverse(self::PRODUCT)], '001');
        self::assertSame(['id' => 17, 'product' => self::PRODUCT], $message->payload());
        self::assertSame(17, $message->deliveryId);
        self::assertSame('001', $message->key());
    }

    public function testThePublisherAndDecoderUseTheSameNormalizedSku(): void
    {
        $product = ProductFactory::fromArray(['sku' => ' abc-001 '] + self::PRODUCT);
        $outgoing = new ProductImported(17, $product);

        self::assertSame('ABC-001', $outgoing->key());
        $incoming = ProductImported::fromPayload($outgoing->payload(), $outgoing->key());
        self::assertSame($outgoing->payload(), $incoming->payload());
    }

    public function testAReferenceCannotBeRedirectedToAnotherProduct(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProductImported::fromPayload(['id' => 17, 'product' => self::PRODUCT], '1');
    }

    public function testAConsistentKafkaKeyAndPayloadCanStillContradictTheRegistry(): void
    {
        // A loose comparison would treat the distinct references "001" and "1" as equal.
        $message = ProductImported::fromPayload(['id' => 17, 'product' => self::PRODUCT], '001');
        $stored = ProductFactory::fromArray(['sku' => '1'] + self::PRODUCT);

        $this->expectException(DeliveryMismatch::class);
        $message->assertMatches($stored);
    }

    public function testTheSameIdentifierCannotCarryAChangedStock(): void
    {
        $message = ProductImported::fromPayload(['id' => 17, 'product' => self::PRODUCT], '001');
        $stored = ProductFactory::fromArray(['stock' => 1] + self::PRODUCT);

        $this->expectException(DeliveryMismatch::class);
        $message->assertMatches($stored);
    }

    public function testAStorageErrorIsNotReportedAsAnInvalidUpload(): void
    {
        foreach (['{', 'null', '{}', json_encode(self::PRODUCT, JSON_THROW_ON_ERROR)] as $json) {
            try {
                ProductFactory::fromJson($json, 'OTHER');
                self::fail('Le registre est illisible ou contient une autre référence.');
            } catch (\UnexpectedValueException $error) {
                self::assertStringNotContainsString('OTHER', $error->getMessage());
            }
        }
    }

    public function testTheMessageRequiresAValidDeliveryNumber(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProductImported::fromPayload(['id' => 0, 'product' => self::PRODUCT], '001');
    }
}
