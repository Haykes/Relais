<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Command\QuarantineCommand;
use App\Messenger\QuarantineHistory;
use App\Messenger\RejectionReason;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class QuarantineCommandTest extends TestCase
{
    public function testAnEmptyHistoryPrintsAnExplanation(): void
    {
        $history = $this->createStub(QuarantineHistory::class);
        $history->method('recent')->willReturn([]);
        $command = new CommandTester(new QuarantineCommand($history));

        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertSame('Aucun message en quarantaine.', trim($command->getDisplay()));
    }

    public function testUnknownReasonsDoNotHideOtherRejectionsOrExposeRawValues(): void
    {
        $coordinates = [
            'last_seen_at' => '2026-12-27 12:00:00',
            'topic' => 'produits',
            'partition_id' => 0,
        ];
        $history = $this->createStub(QuarantineHistory::class);
        $history->method('recent')->willReturn([
            $coordinates + ['kafka_offset' => 99, 'reason' => 'new_internal_code'],
            $coordinates + ['kafka_offset' => 98, 'reason' => RejectionReason::InvalidJson->value],
        ]);
        $command = new CommandTester(new QuarantineCommand($history));

        self::assertSame(Command::SUCCESS, $command->execute([]));
        $output = $command->getDisplay();
        self::assertStringContainsString('Motif inconnu', $output);
        self::assertStringContainsString(RejectionReason::InvalidJson->label(), $output);
        self::assertStringNotContainsString('new_internal_code', $output);
        self::assertSame(2, substr_count($output, 'produits'));
    }
}
