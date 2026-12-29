<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\BatchPayload;
use App\Erp\ImportBatch;
use App\Erp\Product;
use PHPUnit\Framework\TestCase;

final class BatchPayloadTest extends TestCase
{
    public function testTheFingerprintStillMatchesTheStoredProductFormat(): void
    {
        $one = new Product('001', 'Lampe', 'Bureau', '12.30', 0);
        $two = new Product('002', 'Chaise', 'Bureau', '50.00', 1);
        $first = new BatchPayload(new ImportBatch('test-batch-001', 'prix.csv', [$one, $two], null));
        $renamed = new BatchPayload(new ImportBatch('test-batch-001', 'copie.xlsx', [$one, $two], null));
        $reversed = new BatchPayload(new ImportBatch('test-batch-001', 'prix.csv', [$two, $one], null));

        // A batch created by an earlier release must still be recognized after a restart.
        $original = '[{"sku":"001","name":"Lampe","category":"Bureau","price":"12.30","stock":0},'
            . '{"sku":"002","name":"Chaise","category":"Bureau","price":"50.00","stock":1}]';
        self::assertSame($original, $first->json);
        self::assertSame(hash('sha256', $original), $first->fingerprint);
        self::assertSame($first->fingerprint, $renamed->fingerprint);
        self::assertNotSame($first->fingerprint, $reversed->fingerprint);
    }

    public function testTheSameKeyAllowsARenameButRejectsAStockChange(): void
    {
        $lamp = new Product('001', 'Lampe', 'Bureau', '12.30', 0);
        $changed = new Product('001', 'Lampe', 'Bureau', '12.30', 1);
        $original = new BatchPayload(new ImportBatch('test-batch-001', 'prix.csv', [$lamp], null));
        $renamed = new BatchPayload(new ImportBatch('test-batch-001', 'copie.xlsx', [$lamp], null));
        $updated = new BatchPayload(new ImportBatch('test-batch-001', 'copie.xlsx', [$changed], null));
        $renamed->assertSameContent($original->fingerprint);

        $this->expectException(\InvalidArgumentException::class);
        $updated->assertSameContent($original->fingerprint);
    }
}
