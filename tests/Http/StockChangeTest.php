<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Controller\CatalogueController;
use App\Erp\BatchRepository;
use App\Erp\CatalogueWriter;
use App\Erp\Client;
use App\Erp\LocalCatalogue;
use App\Erp\LocalCatalogueController;
use App\Erp\Product;
use App\Http\ValidatedInput;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class StockChangeTest extends TestCase
{
    /** @return iterable<string,array{?int}> */
    public static function previousStocks(): iterable
    {
        yield 'non renseigné' => [null];
        yield 'stock épuisé' => [0];
        yield 'stock disponible' => [3];
    }

    #[DataProvider('previousStocks')]
    public function testTheWebRequestPreservesOptimisticLockingAcrossBothHttpContracts(?int $previous): void
    {
        $catalogue = new LocalCatalogue(new PDO('sqlite::memory:'));
        $catalogue->apply(new Product('007', 'Étui', '', '0.10', $previous ?? 11), 42);
        $erp = new LocalCatalogueController($catalogue);
        $payload = ['sku' => '007', 'stock' => 7, 'version' => 42];
        $webPayload = $previous === null ? $payload : $payload + ['previous' => $previous];

        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($erp, $payload, $previous): MockResponse {
            self::assertIsString($options['body']);
            self::assertSame($payload + ['previous' => $previous], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));
            $result = $erp(Request::create($url, $method, content: $options['body']));
            self::assertSame(200, $result->getStatusCode());

            return new MockResponse((string) $result->getContent());
        });
        $repo = $this->createMock(BatchRepository::class);
        $repo->expects(self::once())->method('onCurrentVersion')->with('007', 42, self::isCallable())
            ->willReturnCallback(static function (string $sku, int $version, callable $write): void {
                $write();
            });
        $controller = new CatalogueController(new CatalogueWriter($repo, new Client($http)), ValidatedInput::standalone());
        $request = Request::create('/api/drift', 'POST', content: json_encode($webPayload, JSON_THROW_ON_ERROR));

        self::assertSame('{"ok":true}', $controller->changeStock($request)->getContent());
        self::assertSame(7, $catalogue->all()[0]['stock']);
    }
}
