<?php

declare(strict_types=1);

namespace App\Tests\BeforeAck;

use App\BeforeAck\CarrierServer;
use App\BeforeAck\ExperimentSuite;
use App\BeforeAck\Variant;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Drive the supervisor through successful recovery and failures at individual phase boundaries. */
final class ExperimentSuiteTest extends TestCase
{
    private MemoryRuntime $legacy;
    private MemoryRuntime $fixed;
    private ExperimentSuite $suite;
    /** @var list<string> */
    private array $errors = [];

    protected function setUp(): void
    {
        $this->legacy = new MemoryRuntime(Variant::Legacy);
        $this->fixed = new MemoryRuntime(Variant::Fixed);
        $this->suite = new ExperimentSuite('local', $this->legacy, $this->fixed);
    }

    public function testSecondParcelWaitsForProofOfReplayAndBothVariantsAreClosed(): void
    {
        $report = $this->suite->run($this->log(...));

        self::assertTrue($report['ok']);
        self::assertSame(['duplicate', 'passed'], array_column($report['cases'], 'status'));
        self::assertSame([], $this->errors);
        self::assertSame([
            'carrier', 'P-42', 'start', 'blocked', 'position', 'interrupt', 'position',
            'restart', 'replay', 'position', 'P-43', 'second', 'position', 'close',
        ], $this->legacy->steps);
        self::assertSame($this->legacy->steps, $this->fixed->steps);
    }

    #[TestWith(['blocked'])]
    #[TestWith(['replay'])]
    #[TestWith(['second'])]
    public function testProofFromAnUnexpectedWorkerStopsOnlyItsVariant(string $step): void
    {
        $this->fixed->foreignProofAt = $step;
        $report = $this->suite->run($this->log(...));

        self::assertFalse($report['ok']);
        self::assertSame(['duplicate', 'inconclusive'], array_column($report['cases'], 'status'));
        self::assertSame([$step, 'close'], array_slice($this->fixed->steps, -2));
        self::assertContains('second', $this->legacy->steps);
    }

    public function testReplayFromTheFirstPidCannotTriggerTheControlPurchase(): void
    {
        $this->fixed->reusePid = true;
        $report = $this->suite->run($this->log(...));
        $case = $report['cases'][1];

        self::assertFalse($report['ok']);
        self::assertSame('inconclusive', $case['status']);
        self::assertSame($case['firstPid'], $case['restartPid']);
        self::assertSame(2, $case['calls']);
        self::assertSame(1, $case['purchases']);
        self::assertSame(0, $case['secondCalls']);
        self::assertSame(['publish', 'purchase', 'crash', 'error'], array_column($case['events'], 'step'));
        self::assertNotContains('P-43', $this->fixed->steps);
    }

    public function testTheSecondPurchaseCannotPredateTheSecondMessage(): void
    {
        $this->fixed->prematureSecondPurchase = true;
        $report = $this->suite->run($this->log(...));

        self::assertFalse($report['ok']);
        self::assertSame(['duplicate', 'inconclusive'], array_column($report['cases'], 'status'));
        self::assertNotContains('interrupt', $this->fixed->steps);
        self::assertNotContains('P-43', $this->fixed->steps);
    }

    public function testLateCommitInvalidatesTheCrashAndOnlyStopsTheAffectedVariant(): void
    {
        $this->legacy->commitDuringInterruption = true;
        $report = $this->suite->run($this->log(...));

        self::assertFalse($report['ok']);
        self::assertSame(['inconclusive', 'passed'], array_column($report['cases'], 'status'));
        self::assertFalse($report['cases'][0]['crashConfirmed']);
        self::assertSame($this->errors[0], $report['cases'][0]['detail']);
        self::assertNotContains('restart', $this->legacy->steps);
        self::assertNotContains('P-43', $this->legacy->steps);
        self::assertContains('close', $this->legacy->steps);
        self::assertContains('close', $this->fixed->steps);
    }

    public function testSystemDetailsRemainInTheLogAfterAPartialStartup(): void
    {
        $this->fixed->failOnStart = true;
        $report = $this->suite->run($this->log(...));

        self::assertSame(['duplicate', 'inconclusive'], array_column($report['cases'], 'status'));
        self::assertSame(['Détail confidentiel du serveur local'], $this->errors);
        self::assertStringNotContainsString('confidentiel', json_encode($report, JSON_THROW_ON_ERROR));
        self::assertSame(['close'], $this->fixed->steps);
    }

    public function testCleanupFailureCannotAbandonTheOtherWorker(): void
    {
        $this->legacy->failOnClose = true;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Erreur de nettoyage');
        try {
            $this->suite->run($this->log(...));
        } finally {
            self::assertContains('close', $this->fixed->steps);
        }
    }

    public function testClosingAnUnstartedServerPreservesAnExistingLedger(): void
    {
        $server = new CarrierServer('beforeack-' . bin2hex(random_bytes(6)));
        $file = $server->directory . '/ledger.sqlite';
        mkdir($server->directory, 0700);
        touch($file);

        try {
            $server->close();
            self::assertFileExists($file);
        } finally {
            unlink($file);
            rmdir($server->directory);
        }
    }

    private function log(string $message, bool $error): void
    {
        if ($error) {
            $this->errors[] = $message;
        }
    }
}
