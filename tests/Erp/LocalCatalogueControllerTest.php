<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\LocalCatalogue;
use App\Erp\LocalCatalogueController;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class LocalCatalogueControllerTest extends TestCase
{
    private LocalCatalogueController $controller;

    protected function setUp(): void
    {
        $this->controller = new LocalCatalogueController(new LocalCatalogue(new PDO('sqlite::memory:')));
    }

    public function testProductAndStockRoundTrip(): void
    {
        $product = ['sku' => '075', 'name' => 'Étui', 'category' => '', 'price' => '0.10', 'stock' => 12];
        $payload = json_encode(['product' => $product, 'version' => 5], JSON_THROW_ON_ERROR);
        $write = ($this->controller)(Request::create('/products', 'POST', content: $payload));
        self::assertSame(200, $write->getStatusCode());
        self::assertSame('{"result":"applied"}', $write->getContent());

        $stock = Request::create('/stock', 'POST', content: '{"sku":"075","stock":0,"version":5,"previous":12}');
        self::assertSame(200, ($this->controller)($stock)->getStatusCode());
        self::assertSame(422, ($this->controller)($stock)->getStatusCode());

        $invalid = Request::create('/stock', 'POST', content: '{"sku":"075","stock":100000000,"version":5,"previous":null}');
        self::assertSame(422, ($this->controller)($invalid)->getStatusCode());
        $list = ($this->controller)(Request::create('/products?format=json'));
        $content = $list->getContent();
        self::assertIsString($content);
        self::assertSame([array_replace($product, ['stock' => 0, 'version' => 5])], json_decode($content, true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string,string}> */
    public static function invalidRequests(): iterable
    {
        yield 'JSON incomplet' => ['/products', '{"a":'];
        yield 'version textuelle' => ['/products', '{"product":{},"version":"42"}'];
        yield 'stock fractionnaire' => ['/stock', '{"sku":"075","version":1,"stock":1.5}'];
        yield 'stock précédent booléen' => ['/stock', '{"sku":"075","version":1,"stock":1,"previous":false}'];
    }

    #[DataProvider('invalidRequests')]
    public function testRejectedRequestsLeaveCatalogueEmpty(string $path, string $payload): void
    {
        $response = ($this->controller)(Request::create($path, 'POST', content: $payload));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('[]', ($this->controller)(Request::create('/products'))->getContent());
    }
}
