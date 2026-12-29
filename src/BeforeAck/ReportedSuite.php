<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Validate a pair of outcomes independently of their display order. */
final readonly class ReportedSuite
{
    public function __construct(private ReportFields $data)
    {
    }

    /** Check timing, recompute the comparison and verify that the published summary agrees with it. */
    public function validate(?string $expectedRunId = null): void
    {
        // Only the writer knows the ID of the run that just completed.
        if ($expectedRunId !== null) {
            $this->data->assertMatches(['runId' => $expectedRunId]);
        }
        $this->validateTiming();
        $this->validateSummary(Verdict::comparison($this->outcomes()));
    }

    /** Monotonic duration has millisecond precision while wall timestamps are rounded to seconds. */
    private function validateTiming(): void
    {
        if ($this->data->timestamp('finishedAt') < $this->data->timestamp('startedAt')) {
            throw new \UnexpectedValueException('La fin de l’essai précède son démarrage.');
        }
        $this->data->nonNegativeInteger('durationMs');
    }

    /** The console uses the error message and the UI also relies on the success flag. */
    private function validateSummary(?int $code): void
    {
        if ($code === null) {
            throw new \UnexpectedValueException('Chaque variante doit apparaître une seule fois.');
        }
        if ($code === 0) {
            $this->data->assertMatches(['ok' => true, 'error' => null]);

            return;
        }
        $this->data->assertMatches(['ok' => false]);
        $this->data->text('error');
    }

    /**
     * Check both sets of Kafka coordinates against the same run ID.
     *
     * @return list<array{id:string,status:string}>
     */
    private function outcomes(): array
    {
        $runId = $this->data->text('runId');

        return array_map(
            static fn (ReportFields $case): array => (new ReportedCase($case))->outcome($runId),
            $this->data->records('cases'),
        );
    }
}
