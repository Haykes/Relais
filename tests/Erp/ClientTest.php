<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\Client;
use App\Erp\ProductFactory;
use App\Erp\StockChange;
use App\Erp\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

final class ClientTest extends TestCase
{
    private const ITEM = [
        'sku' => '0012', 'stock' => 0, 'price' => '29.90',
        'name' => 'Test', 'category' => '', 'version' => 23,
    ];

    /** @param array<mixed> $body */
    private static function client(array $body, int $code = 200): Client
    {
        return new Client(new MockHttpClient(new JsonMockResponse($body, ['http_code' => $code])));
    }

    public function testTheErpReturnsAProductIndexedByItsExactSku(): void
    {
        $items = self::client([self::ITEM])->products();
        self::assertCount(1, $items);
        self::assertSame(0, $items['0012']->product->stock);
        self::assertSame(23, $items['0012']->version);
    }

    /** @return iterable<string,array{array<mixed>}> */
    public static function malformedCatalogues(): iterable
    {
        yield 'error instead of list' => [['error' => 'retry later']];
        yield 'duplicate reference' => [[self::ITEM, self::ITEM]];
        yield 'duplicate after normalisation' => [[self::ITEM, ['sku' => ' 0012 '] + self::ITEM]];
        yield 'array instead of product' => [[array_values(self::ITEM)]];
        yield 'non-object after a valid product' => [[self::ITEM, null]];
        yield 'nested product field' => [[['name' => ['fr' => 'Lampe']] + self::ITEM]];
        yield 'missing name' => [[['version' => 42]]];
        yield 'invalid version' => [[['version' => 0] + self::ITEM]];
    }

    /** @param array<mixed> $data */
    #[DataProvider('malformedCatalogues')]
    public function testBrokenAnswersAreNotSilentlyTreatedAsMissingProducts(array $data): void
    {
        $this->expectException(\UnexpectedValueException::class);
        self::client($data)->products();
    }

    /** @return iterable<string,array{string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'empty object' => ['{}'];
        yield 'object with a numeric key' => [json_encode((object) [self::ITEM], JSON_THROW_ON_ERROR)];
        yield 'incomplete response' => ['[{"sku":'];
        yield 'null' => ['null'];
    }

    #[DataProvider('invalidDocuments')]
    public function testInvalidDocumentsNeverStandInForACatalogue(string $json): void
    {
        $client = new Client(new MockHttpClient(new MockResponse($json)));
        $this->expectException(\UnexpectedValueException::class);
        $client->products();
    }

    public function testAValidEmptyCatalogueIsRecognised(): void
    {
        $client = new Client(new MockHttpClient(new MockResponse(" \r\n []")));
        self::assertSame([], $client->products());
    }

    public function testAProblemIsReportedAsAnUnavailableService(): void
    {
        self::assertFalse(self::client(['ok' => true], 503)->isOnline());
        self::assertFalse(self::client(['ok' => true], 202)->isOnline());
        self::assertFalse(self::client(['ok' => false])->isOnline());
        self::assertTrue(self::client(['ok' => true])->isOnline());
    }

    /** @return iterable<string,array{int,class-string<\Throwable>}> */
    public static function responseErrors(): iterable
    {
        yield 'partial content' => [206, \UnexpectedValueException::class];
        yield 'redirect' => [302, RedirectionExceptionInterface::class];
        yield 'request rejected' => [422, ClientExceptionInterface::class];
        yield 'unavailable service' => [503, ServerExceptionInterface::class];
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('responseErrors')]
    public function testTheStatusTakesPrecedenceOverAValidProductList(int $status, string $exception): void
    {
        $this->expectException($exception);
        self::client([self::ITEM], $status)->products();
    }

    public function testAStockConflictKeepsItsActionableError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Actualisez le catalogue.');
        self::client(['error' => 'conflit'], 422)->changeStock(new StockChange('0012', 0, 23, 1));
    }

    public function testAnAcceptedStockChangeDoesNotConfirmTheUpdate(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        self::client(['ok' => true], 202)->changeStock(new StockChange('0012', 0, 23));
    }

    public function testAnAcceptedDeliveryStillNeedsConfirmation(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        self::client(['result' => 'applied'], 202)->write(23, ProductFactory::fromArray(self::ITEM));
    }

    public function testTheClientRecognisesEveryConfirmedDeliveryOutcome(): void
    {
        $product = ProductFactory::fromArray(self::ITEM);
        foreach (WriteResult::cases() as $outcome) {
            $erp = self::client(['result' => $outcome->value]);
            self::assertSame($outcome, $erp->write(23, $product));
        }
    }

    public function testAnUnconfirmedStockUpdateCannotBeReportedAsSuccessful(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        self::client(['ok' => false])->changeStock(new StockChange('0012', 0, 23));
    }

    public function testAWrongAcknowledgementCannotCompleteADelivery(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        self::client(['result' => 'unknown'])->write(23, ProductFactory::fromArray(self::ITEM));
    }
}
