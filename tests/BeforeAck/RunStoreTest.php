<?php

declare(strict_types=1);

namespace App\Tests\BeforeAck;

use App\BeforeAck\ExperimentSuite;
use App\BeforeAck\RunCommand;
use App\BeforeAck\RunStore;
use App\BeforeAck\Variant;
use App\BeforeAck\Verdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Exercise the shared-volume protocol using a private directory for each run.
 *
 * @phpstan-import-type SuiteReport from ExperimentSuite
 */
final class RunStoreTest extends TestCase
{
    private string $dir;
    private RunStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ba-store-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->store = new RunStore($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (['.suite.lock', 'active', 'pending', 'report.json', 'heartbeat', 'error'] as $file) {
            if (is_file($this->dir . '/' . $file)) {
                unlink($this->dir . '/' . $file);
            }
        }
        rmdir($this->dir);
    }

    /**
     * Start with genuine case reports. Each test can then change just the field under scrutiny.
     *
     * @return SuiteReport
     */
    private function report(string $id, bool $interrupt = false, Variant $fixedBehavior = Variant::Fixed): array
    {
        $legacy = new MemoryRuntime(Variant::Legacy);
        $legacy->failOnStart = $interrupt;
        $suite = new ExperimentSuite($id, $legacy, new MemoryRuntime($fixedBehavior));

        return $suite->run(static function (): void {
        });
    }

    public function testSecondClickAndCliCannotDuplicateAnExistingRequest(): void
    {
        self::assertTrue($this->store->schedule()['busy']);
        $ticket = $this->store->pending();
        self::assertNotNull($ticket);
        $this->store->schedule();
        self::assertSame($ticket, $this->store->pending());
        self::assertNull($this->store->run(null, $this->report(...)));
        self::assertNull($this->store->run('stale', $this->report(...)));
        $report = $this->store->run($ticket, $this->report(...));
        self::assertNotNull($report);
        self::assertSame($ticket, $report['runId']);
        self::assertNull($this->store->pending());
        self::assertFalse($this->store->status()['busy']);
        self::assertSame($report, $this->store->status()['report']);
        self::assertNull($this->store->run($ticket, $this->report(...)));
    }

    public function testAStaleCommandReportsAnInvalidRequestAndKeepsTheNewTicket(): void
    {
        $this->store->schedule();
        $ticket = $this->store->pending();
        self::assertNotNull($ticket);

        $command = new CommandTester(new RunCommand($this->store));
        self::assertSame(Command::INVALID, $command->execute(['--ticket' => 'stale']));
        self::assertStringContainsString('Essai en cours ou demande déjà traitée.', $command->getDisplay());
        self::assertSame($ticket, $this->store->pending());
        self::assertNull($this->store->status()['report']);
    }

    #[TestWith([''])]
    #[TestWith(['1234567890abcdef-extra'])]
    #[TestWith(['2026-12-27T13:00:00+00:00-extra'])]
    public function testACorruptTicketBlocksManualAndWebRunsWithoutLosingTheLastReport(string $contents): void
    {
        $last = $this->store->run(null, $this->report(...));
        $path = $this->dir . '/pending';
        file_put_contents($path, $contents);

        $status = $this->store->status();
        self::assertFalse($status['online']);
        self::assertSame('Le ticket BeforeAck est endommagé.', $status['error']);
        self::assertSame($last, $status['report']);

        foreach ([$this->store->schedule(...), fn () => $this->store->run(null, $this->report(...))] as $start) {
            try {
                $start();
                self::fail('Le ticket endommagé a été ignoré.');
            } catch (\UnexpectedValueException $error) {
                self::assertSame($status['error'], $error->getMessage());
            }
        }
        self::assertSame($contents, file_get_contents($path));
        self::assertFileDoesNotExist($this->dir . '/active');
    }

    public function testAnUnreadableTicketCannotBeMistakenForAnIdleSupervisor(): void
    {
        $this->store->schedule();
        $path = $this->dir . '/pending';
        chmod($path, 0000);
        try {
            if (is_readable($path)) {
                self::markTestSkipped('Ce processus peut lire les fichiers sans droits de lecture.');
            }
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage('Lecture de la demande BeforeAck impossible.');
            $this->store->run(null, $this->report(...));
        } finally {
            chmod($path, 0600);
        }
    }

    public function testOlderTicketIsReplacedWithAnIdentifierSuitableForKafka(): void
    {
        $ticket = '2026-12-27T13:00:00+00:00';
        file_put_contents($this->dir . '/pending', $ticket);
        $report = $this->store->run($ticket, $this->report(...));

        self::assertNotNull($report);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/D', $report['runId']);
        self::assertNull($this->store->pending());
    }

    public function testLegacyErrorDisappearsAfterTheNextSuccessfulRun(): void
    {
        touch($this->dir . '/error');
        self::assertNotNull($this->store->status()['error']);
        $this->store->run(null, $this->report(...));
        self::assertNull($this->store->status()['error']);
    }

    public function testManualRunIsVisibleAndExclusiveUntilReportIsPublished(): void
    {
        $other = new RunStore($this->dir);
        $this->store->run(null, function (string $id) use ($other): array {
            self::assertTrue($other->status()['busy']);
            self::assertNotNull($other->status()['since']);
            self::assertTrue($other->schedule()['busy']);
            self::assertNull($other->pending());
            self::assertNull($other->run(null, $this->report(...)));

            return $this->report($id);
        });
        self::assertFalse($other->status()['busy']);
        self::assertNull($other->status()['error']);
    }

    public function testInterruptedSuiteKeepsPreviousReportAndCanBeRelaunched(): void
    {
        $last = $this->store->run(null, $this->report(...));
        $this->store->schedule();
        try {
            $this->store->run($this->store->pending(), static fn () => throw new \RuntimeException('Arrêt'));
            self::fail('Exception attendue');
        } catch (\RuntimeException $exception) {
            self::assertSame('Arrêt', $exception->getMessage());
        }
        $status = $this->store->status();
        self::assertFalse($status['busy']);
        self::assertNotNull($status['error']);
        self::assertSame($last, $status['report']);
        self::assertNull($this->store->pending());
        $this->store->run(null, $this->report(...));
        self::assertNull($this->store->status()['error']);
    }

    public function testPreviousReportRemainsVisibleUntilTheNewRunFinishes(): void
    {
        $previous = $this->store->run(null, $this->report(...));
        $pending = $this->store->schedule();
        self::assertTrue($pending['busy']);
        self::assertSame($previous, $pending['report']);

        $next = $this->store->run($this->store->pending(), function (string $id) use ($previous): array {
            $active = $this->store->status();
            self::assertNull($active['error']);
            self::assertSame($previous, $active['report']);

            return $this->report($id);
        });

        self::assertNotSame($previous, $next);
        self::assertSame($next, $this->store->status()['report']);
    }

    public function testEarlierSupervisorCannotCancelNewerRequest(): void
    {
        $this->store->schedule();
        $ticket = $this->store->pending();
        self::assertNotNull($ticket);
        $this->store->cancelPending($ticket);
        self::assertNotNull($this->store->status()['error']);
        $this->store->schedule();
        $this->store->cancelPending($ticket);
        self::assertNotNull($this->store->pending());
        self::assertNotNull($this->store->run($this->store->pending(), $this->report(...)));
    }

    public function testMalformedReportAndOutdatedHeartbeatAreReported(): void
    {
        touch($this->dir . '/heartbeat', time() - 60);
        file_put_contents($this->dir . '/report.json', '{"runId":');
        $status = $this->store->status();
        self::assertFalse($status['online']);
        self::assertNotNull($status['error']);
        self::assertNull($status['report']);
        $this->store->heartbeat();
        self::assertTrue($this->store->status()['online']);
    }

    public function testValidJsonWithoutBothCasesIsNotPresentedAsAResult(): void
    {
        $report = $this->report('old');
        array_pop($report['cases']);
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));
        $status = $this->store->status();
        self::assertNull($status['report']);
        self::assertNotNull($status['error']);
    }

    public function testInvalidTimelineCannotReachTheInterface(): void
    {
        $report = $this->report('old');
        $report['cases'][1]['events'] = [null];
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));
        $status = $this->store->status();
        self::assertNull($status['report']);
        self::assertNotNull($status['error']);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidMetadata(): iterable
    {
        yield 'identifiant vide' => [['runId' => ' ']];
        yield 'début absent' => [['startedAt' => null]];
        yield 'fin vide' => [['finishedAt' => '']];
        yield 'date impossible' => [['startedAt' => '2026-02-31T12:00:00+00:00']];
        yield 'date tronquée' => [['finishedAt' => '2026-12-27']];
        yield 'caractère nul' => [['finishedAt' => "2026-12-27T12:00:00+00:00\0"]];
        yield 'chronologie inversée' => [[
            'startedAt' => '2026-12-27T12:00:00+00:00',
            'finishedAt' => '2026-12-27T11:59:59+00:00',
        ]];
        yield 'durée négative' => [['durationMs' => -1]];
        yield 'durée textuelle' => [['durationMs' => '10']];
        yield 'succès avec une erreur' => [['error' => 'Essai interrompu.']];
    }

    /** @param array<string,mixed> $changes */
    #[DataProvider('invalidMetadata')]
    public function testUnreadableMetadataIsReportedEvenWhenBothCasesAreValid(array $changes): void
    {
        $report = $changes + $this->report('old');
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));

        $status = $this->store->status();
        self::assertNull($status['report']);
        self::assertNotNull($status['error']);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidCases(): iterable
    {
        yield 'deux fois le témoin' => [['id' => 'legacy']];
        yield 'variante inconnue' => [['id' => 'other']];
        yield 'topic du témoin' => [['topic' => 'beforeack-old-legacy']];
        yield 'topic d’un autre essai' => [['topic' => 'beforeack-other-fixed']];
        yield 'groupe d’un autre essai' => [['group' => 'beforeack-other-fixed-workers']];
        yield 'groupe absent' => [['group' => null]];
        yield 'mauvaise partition' => [['partition' => 1]];
        yield 'partition sous forme de texte' => [['partition' => '0']];
        yield 'libellé du témoin' => [['label' => Variant::Legacy->label()]];
        yield 'détail trompeur' => [['detail' => Verdict::Duplicate->detail()]];
        yield 'verdict absent' => [['status' => null]];
        yield 'verdict inconnu' => [['status' => 'done']];
        yield 'aucune chronologie malgré le succès' => [['events' => []]];
        yield 'chronologie interrompue malgré le succès' => [['events' => [['step' => 'error', 'label' => 'Arrêt']]]];
        yield 'position finale absente' => [['finalOffset' => null]];
        yield 'aucune coupure malgré le succès' => [['crashConfirmed' => false]];
        yield 'deux achats malgré le succès' => [['purchases' => 2]];
    }

    /** @param array<string,mixed> $changes */
    #[DataProvider('invalidCases')]
    public function testContradictoryOrIncompleteProofCannotBePresentedAsSuccess(array $changes): void
    {
        $report = $this->report('old');
        $report['cases'][1] = $changes + $report['cases'][1];
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));

        $status = $this->store->status();
        self::assertNull($status['report']);
        self::assertNotNull($status['error']);
    }

    public function testCaseIdentityDoesNotDependOnDisplayOrder(): void
    {
        $report = $this->report('old');
        $report['cases'] = array_reverse($report['cases']);
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));

        self::assertSame($report, $this->store->status()['report']);
    }

    public function testRepeatedVariantCannotPassAsAnInterruptedRun(): void
    {
        $report = $this->report('old', interrupt: true);
        $report['cases'][1] = $report['cases'][0];
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));

        self::assertNull($this->store->status()['report']);
        self::assertNotNull($this->store->status()['error']);
    }

    public function testSuccessfulReportHasAnExplicitlyEmptyError(): void
    {
        $report = $this->report('old');
        unset($report['error']);
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));

        self::assertNull($this->store->status()['report']);
        self::assertNotNull($this->store->status()['error']);
    }

    public function testAnUnsuccessfulRunMustExplainItsFailure(): void
    {
        $report = $this->report('old', interrupt: true);
        foreach ([null, ' ', false] as $error) {
            $invalid = ['error' => $error] + $report;
            file_put_contents($this->dir . '/report.json', json_encode($invalid, JSON_THROW_ON_ERROR));

            self::assertNull($this->store->status()['report']);
            self::assertNotNull($this->store->status()['error']);
        }
    }

    public function testAnInterruptedVariantIsReadableButCannotMakeTheSuitePass(): void
    {
        $report = $this->store->run(null, fn (string $id): array => $this->report($id, interrupt: true));
        self::assertNotNull($report);
        self::assertFalse($report['ok']);
        self::assertSame($report, $this->store->status()['report']);

        $report['ok'] = true;
        file_put_contents($this->dir . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));
        self::assertNull($this->store->status()['report']);
    }

    public function testAProvenRegressionRemainsAvailableForDiagnosis(): void
    {
        // Simulate the original bug by giving the fixed variant a new key on every attempt.
        $report = $this->store->run(null, fn (string $id): array => $this->report($id, fixedBehavior: Variant::Legacy));

        self::assertNotNull($report);
        self::assertFalse($report['ok']);
        self::assertSame(['duplicate', 'duplicate'], array_column($report['cases'], 'status'));
        self::assertSame($report, $this->store->status()['report']);
        self::assertNull($this->store->status()['error']);
    }

    public function testARejectedPublicationPreservesTheLastReportAndAllowsAnotherRun(): void
    {
        $last = $this->store->run(null, $this->report(...));
        self::assertNotNull($last);
        foreach (['stale', 'mixed', 'incomplete'] as $problem) {
            $this->store->schedule();
            try {
                $this->store->run($this->store->pending(), function (string $id) use ($problem, $last): array {
                    if ($problem === 'stale') {
                        return $last;
                    }
                    if ($problem === 'mixed') {
                        $current = $this->report($id);
                        $current['cases'][1] = $last['cases'][1];

                        return $current;
                    }

                    return ['runId' => $id, 'ok' => true, 'cases' => []];
                });
                self::fail('Un rapport invalide a remplacé le résultat précédent.');
            } catch (\UnexpectedValueException) {
                $status = $this->store->status();
                self::assertFalse($status['busy']);
                self::assertNotNull($status['error']);
                self::assertSame($last, $status['report']);
            }
        }

        $this->store->run(null, $this->report(...));
        self::assertNull($this->store->status()['error']);
    }
}
