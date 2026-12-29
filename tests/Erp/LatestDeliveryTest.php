<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\CatalogueConflict;
use App\Erp\LatestDelivery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LatestDeliveryTest extends TestCase
{
    public function testOnlyTheLastCompletedVersionCanBeEdited(): void
    {
        $delivery = new LatestDelivery('001', ['id' => 5, 'state' => 'done']);
        $delivery->assertWritable(5);

        $this->expectException(CatalogueConflict::class);
        $delivery->assertWritable(4);
    }

    /** @return iterable<string,array{array{id:int,state:string}|null,string}> */
    public static function blockedEdits(): iterable
    {
        yield 'référence inconnue' => [null, '001 a changé'];
        yield 'en attente' => [['id' => 5, 'state' => 'queued'], 'en cours'];
        yield 'publication en cours' => [['id' => 6, 'state' => 'sent'], 'en cours'];
        yield 'échec' => [['id' => 5, 'state' => 'failed'], '001 a changé'];
        yield 'remplacé' => [['id' => 5, 'state' => 'obsolete'], '001 a changé'];
        yield 'nouvelle version' => [['id' => 6, 'state' => 'done'], '001 a changé'];
    }

    /** @param array{id:int,state:string}|null $row */
    #[DataProvider('blockedEdits')]
    public function testRejectsStockEditsBeforeCallingTheErp(?array $row, string $reason): void
    {
        $this->expectException(CatalogueConflict::class);
        $this->expectExceptionMessage($reason);
        (new LatestDelivery('001', $row))->assertWritable(5);
    }
}
