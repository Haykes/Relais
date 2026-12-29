<?php

declare(strict_types=1);

namespace App\Tests\BeforeAck;

use App\BeforeAck\Verdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Check the distinction between incomplete evidence and a proven duplicate charge. */
final class VerdictTest extends TestCase
{
    private const array PROOF = [
        'crashConfirmed' => true, 'firstPid' => 10, 'restartPid' => 20,
        'offset' => 7, 'replayedOffset' => 7, 'committedOffset' => 8, 'finalOffset' => 9,
        'calls' => 2, 'purchases' => 1, 'secondCalls' => 1, 'secondPurchases' => 1,
    ];

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function verdicts(): iterable
    {
        yield 'preuve complète' => [[], 'passed'];
        yield 'doublon P-42' => [['purchases' => 2], 'duplicate'];
        yield 'bon total mais mauvais colis' => [['purchases' => 2, 'secondPurchases' => 0], 'failed'];
        yield 'second achat injustement supprimé' => [['secondPurchases' => 0], 'failed'];
        yield 'aucun achat' => [['purchases' => 0], 'failed'];
        yield 'pas de coupure' => [['crashConfirmed' => false], 'inconclusive'];
        yield 'même processus' => [['restartPid' => 10], 'inconclusive'];
        yield 'autre enregistrement' => [['replayedOffset' => 8], 'inconclusive'];
        yield 'commit manquant' => [['committedOffset' => null], 'inconclusive'];
        yield 'offset inchangé après P-43' => [['finalOffset' => 8], 'inconclusive'];
        yield 'second appel non observé' => [['calls' => 1], 'inconclusive'];
        yield 'double appel pour le colis témoin' => [['secondCalls' => 2], 'inconclusive'];
        yield 'mauvais PID' => [['firstPid' => 0], 'inconclusive'];
        yield 'offset négatif' => [['offset' => -1, 'replayedOffset' => -1, 'committedOffset' => 0, 'finalOffset' => 1], 'inconclusive'];
        yield 'coupure ambiguë' => [['crashConfirmed' => 'false'], 'inconclusive'];
        yield 'compteur négatif du premier colis' => [['purchases' => -1], 'inconclusive'];
        yield 'compteur négatif du second colis' => [['secondPurchases' => -1], 'inconclusive'];
        yield 'nombre sous forme de texte' => [['purchases' => '1'], 'inconclusive'];
        yield 'aucun achat observé pour le second colis' => [['secondPurchases' => null], 'inconclusive'];
    }

    public function testMissingObservationsNeverCountAsProof(): void
    {
        foreach (array_keys(self::PROOF) as $key) {
            $proof = self::PROOF;
            unset($proof[$key]);
            self::assertSame(Verdict::Inconclusive, Verdict::evaluate($proof), $key);
        }
    }

    /** @param array<string,mixed> $changes */
    #[DataProvider('verdicts')]
    public function testProofIsNecessary(array $changes, string $expected): void
    {
        $verdict = Verdict::evaluate($changes + self::PROOF);
        self::assertSame($expected, $verdict->value);
        self::assertNotEmpty($verdict->detail());
    }

    public function testSuiteRequiresBothTheRegressionAndItsCorrection(): void
    {
        $legacy = ['id' => 'legacy', 'status' => 'duplicate'];
        $fixed = ['id' => 'fixed', 'status' => 'passed'];

        self::assertSame(0, Verdict::exitCode([$legacy, $fixed]));
        self::assertSame(1, Verdict::exitCode([$legacy, ['id' => 'fixed', 'status' => 'duplicate']]));
        self::assertSame(1, Verdict::exitCode([['id' => 'legacy', 'status' => 'passed'], $fixed]));
        self::assertSame(2, Verdict::exitCode([$fixed]));
        self::assertSame(2, Verdict::exitCode([['id' => 'legacy', 'status' => 'inconclusive'], $fixed]));
    }
}
