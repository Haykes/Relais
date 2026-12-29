<?php

declare(strict_types=1);

namespace App\BeforeAck;

/**
 * Keep the control and fixed runs in step. A failure in one leaves the other free to finish.
 *
 * @phpstan-import-type CaseReport from CaseProgress
 * @phpstan-type SuiteReport array{
 *     runId:string, startedAt:string, finishedAt:string, durationMs:int,
 *     ok:bool, error:?string, cases:list<CaseReport>
 * }
 */
final readonly class ExperimentSuite
{
    private Experiment $legacy;
    private Experiment $fixed;

    public function __construct(
        private string $id,
        ?ExperimentRuntime $legacy = null,
        ?ExperimentRuntime $fixed = null,
    ) {
        $this->legacy = new Experiment($id, Variant::Legacy, $legacy);
        $this->fixed = new Experiment($id, Variant::Fixed, $fixed);
    }

    /**
     * Collect both reports, including partial results. The logger receives a message and an error flag.
     *
     * @param callable(string,bool):void $log
     * @return SuiteReport
     */
    public function run(callable $log): array
    {
        $start = hrtime(true);
        $startedAt = gmdate(DATE_ATOM);

        try {
            $this->runPhases($log);
        } finally {
            $this->close();
        }

        // Measure elapsed time through cleanup with a monotonic clock.
        $durationMs = (int) round((hrtime(true) - $start) / 1e6);
        $cases = [$this->legacy->report(), $this->fixed->report()];
        $code = Verdict::exitCode($cases);

        return [
            'runId' => $this->id,
            'startedAt' => $startedAt,
            'finishedAt' => gmdate(DATE_ATOM),
            'durationMs' => $durationMs,
            'ok' => $code === 0,
            'error' => self::errorMessage($code),
            'cases' => $cases,
        ];
    }

    /**
     * Run each phase for all remaining variants before starting the next phase.
     *
     * @param callable(string,bool):void $log
     */
    private function runPhases(callable $log): void
    {
        $active = [$this->legacy, $this->fixed];
        foreach (Phase::cases() as $phase) {
            foreach ($active as $index => $experiment) {
                $log($experiment->variant->label() . ' · ' . $phase->value, false);
                try {
                    $experiment->run($phase);
                } catch (\Throwable $error) {
                    // Never retry a failed phase. Another purchase would change the evidence.
                    $log($error->getMessage(), true);
                    $experiment->fail($phase->publicMessage($error));
                    unset($active[$index]);
                }
            }
        }
    }

    private static function errorMessage(int $code): ?string
    {
        return match ($code) {
            0 => null,
            1 => 'Le témoin doit produire un doublon et la version corrigée un achat par colis.',
            default => 'La reprise n’a pas pu être démontrée pour les deux versions.',
        };
    }

    private function close(): void
    {
        // A cleanup failure in one variant must not leave the other running.
        try {
            $this->legacy->close();
        } finally {
            $this->fixed->close();
        }
    }
}
