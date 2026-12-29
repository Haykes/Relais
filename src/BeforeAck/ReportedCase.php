<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Rebuild one variant's outcome from the recorded observations before comparing runs. */
final readonly class ReportedCase
{
    private const array COMPLETE_TIMELINE = ['publish', 'purchase', 'crash', 'replay', 'second'];

    public function __construct(private ReportFields $data)
    {
    }

    /**
     * Return only the validated variant ID and verdict needed by the suite.
     *
     * @return array{id:string,status:string}
     */
    public function outcome(string $runId): array
    {
        $variant = $this->variant($runId);
        $verdict = $this->verdict();
        $this->validateTimeline($verdict);

        return ['id' => $variant->value, 'status' => $verdict->value];
    }

    /** Reject a valid variant name paired with coordinates from a different experiment. */
    private function variant(string $runId): Variant
    {
        $variant = Variant::tryFrom($this->data->text('id'))
            ?? throw new \UnexpectedValueException('Variante inconnue.');
        $this->data->assertMatches($variant->identity($runId));

        return $variant;
    }

    /** An interrupted run may have a short timeline. Each recorded step still needs a display label. */
    private function validateTimeline(Verdict $verdict): void
    {
        $steps = [];
        foreach ($this->data->records('events') as $event) {
            $event->text('label');
            $steps[] = $event->text('step');
        }

        if ($verdict !== Verdict::Inconclusive && $steps !== self::COMPLETE_TIMELINE) {
            throw new \UnexpectedValueException('Chronologie de reprise incomplète.');
        }
    }

    private function verdict(): Verdict
    {
        // A worker can fail after the final purchase. Preserve its diagnostic even if the counts look complete.
        if ($this->data->text('status') === Verdict::Inconclusive->value) {
            $this->data->text('detail');

            return Verdict::Inconclusive;
        }

        // Reject a claimed success unless both the verdict and its explanation match the observations.
        $verdict = Verdict::evaluate($this->data->values);
        $this->data->assertMatches(['status' => $verdict->value, 'detail' => $verdict->detail()]);

        return $verdict;
    }
}
