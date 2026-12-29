<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\HeartbeatStore;
use App\Erp\ServiceHeartbeat;
use PHPUnit\Framework\TestCase;

final class ServiceHeartbeatTest extends TestCase
{
    public function testTheWorkerAndPublisherDoNotMaskEachOther(): void
    {
        $signals = [];
        $store = $this->createMock(HeartbeatStore::class);
        $store->expects(self::exactly(2))->method('heartbeat')
            ->willReturnCallback(static function (string $service) use (&$signals): void {
                $signals[] = $service;
            });
        $heartbeat = new ServiceHeartbeat($store);

        $heartbeat->tick('worker');
        $heartbeat->tick('worker');
        $heartbeat->tick('publisher');
        $heartbeat->tick('publisher');

        self::assertSame(['worker', 'publisher'], $signals);
    }
}
