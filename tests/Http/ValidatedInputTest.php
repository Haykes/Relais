<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\ValidatedInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ValidatedInputTest extends TestCase
{
    public function testStockZeroAndPreviousZeroArePreserved(): void
    {
        $request = Request::create('/api/drift', 'POST', content: '{"sku":"A-1","version":2,"stock":0,"previous":0}');
        $change = ValidatedInput::standalone()->stockChange($request);
        self::assertSame(0, $change->stock);
        self::assertSame(0, $change->previous);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidChanges(): iterable
    {
        yield 'wrong reference' => ['{"sku":"A B","version":1,"stock":1}'];
        yield 'wrong type' => ['{"sku":"A","version":2,"stock":"12"}'];
        yield 'no coercion' => ['{"sku":"A","version":true,"stock":3}'];
        yield 'negative' => ['{"sku":"A","version":1,"stock":-1}'];
        yield 'too high' => ['{"sku":"A","version":1,"stock":100000000}'];
        yield 'unknown version' => ['{"sku":"A","version":0,"stock":2}'];
        yield 'wrong previous stock' => ['{"sku":"A","version":1,"stock":3,"previous":null}'];
        yield 'negative previous stock' => ['{"sku":"A","version":1,"stock":3,"previous":-1}'];
        yield 'oversized previous stock' => ['{"sku":"A","version":1,"stock":3,"previous":100000000}'];
        yield 'text previous stock' => ['{"sku":"A","version":1,"stock":3,"previous":"0"}'];
        yield 'not an object' => ['[]'];
    }

    #[DataProvider('invalidChanges')]
    public function testRejectInvalidStockChanges(string $body): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ValidatedInput::standalone()->stockChange(Request::create('/api/drift', 'POST', content: $body));
    }

    public function testRetryAcceptsAJsonObjectWithLeadingWhitespace(): void
    {
        $request = Request::create('/api/retry', 'POST', content: " \r\n" . '{"batch":15}');
        self::assertSame(15, ValidatedInput::standalone()->retry($request)->batch);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidBatches(): iterable
    {
        yield 'non-object' => ['null'];
        yield 'array' => ['[{"batch":5}]'];
        yield 'missing' => ['{}'];
        yield 'null' => ['{"batch":null}'];
        yield 'float' => ['{"batch":1.0}'];
        yield 'text' => ['{"batch":"1"}'];
        yield 'boolean' => ['{"batch":true}'];
        yield 'zero' => ['{"batch":0}'];
        yield 'negative' => ['{"batch":-1}'];
    }

    #[DataProvider('invalidBatches')]
    public function testRejectsAnInvalidBatchIdentifier(string $body): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ValidatedInput::standalone()->retry(Request::create('/api/retry', 'POST', content: $body));
    }
}
