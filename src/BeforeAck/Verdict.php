<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Evaluate an individual recovery and compare it with the other variant by ID. */
enum Verdict: string
{
    case Passed = 'passed';
    case Duplicate = 'duplicate';
    case Failed = 'failed';
    case Inconclusive = 'inconclusive';

    /**
     * Classify label purchases only after the restart, offsets and call counts establish a replay.
     *
     * @param array<array-key,mixed> $observations
     */
    public static function evaluate(array $observations): self
    {
        $evidence = new RecoveryEvidence($observations);
        if (!$evidence->isComplete()) {
            return self::Inconclusive;
        }

        // An order-wide key would also suppress the legitimate purchase for P-43.
        return match ([$evidence->purchases, $evidence->secondPurchases]) {
            [1, 1] => self::Passed,
            [2, 1] => self::Duplicate,
            default => self::Failed,
        };
    }

    /**
     * Explain the observed purchases separately from cases where the recovery could not be
     * verified.
     */
    public function detail(): string
    {
        return match ($this) {
            self::Passed => 'Deux appels pour P-42, un seul achat. P-43 a aussi son étiquette.',
            self::Duplicate => 'Deux achats pour P-42 après relecture du même événement.',
            self::Failed => 'Chaque colis doit recevoir exactement une étiquette.',
            self::Inconclusive => 'Les observations ne suffisent pas à prouver la reprise.',
        };
    }

    /**
     * The control must reproduce the duplicate charge before the suite can confirm the fix.
     *
     * @param list<array<string,mixed>> $cases
     */
    public static function exitCode(array $cases): int
    {
        return self::comparison($cases) ?? 2;
    }

    /**
     * Return null for a malformed comparison, 2 for an interrupted run, 1 for a regression and 0 for success.
     * The reader rejects malformed reports while the console maps both missing and incomplete evidence to 2.
     *
     * @param list<array<string,mixed>> $cases
     */
    public static function comparison(array $cases): ?int
    {
        if (count($cases) !== 2) {
            return null;
        }
        $results = array_column($cases, 'status', 'id');
        if (!isset($results['legacy'], $results['fixed'])) {
            return null;
        }

        return self::compare($results['legacy'], $results['fixed']);
    }

    private static function compare(mixed $legacy, mixed $fixed): int
    {
        if (in_array(self::Inconclusive->value, [$legacy, $fixed], true)) {
            return 2;
        }

        return self::Duplicate->value === $legacy && self::Passed->value === $fixed ? 0 : 1;
    }
}
