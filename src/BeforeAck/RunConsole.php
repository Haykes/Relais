<?php

declare(strict_types=1);

namespace App\BeforeAck;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Keep technical diagnostics in the local console. Escape exception text before applying console styles.
 *
 * @phpstan-import-type SuiteReport from ExperimentSuite
 */
final readonly class RunConsole
{
    public function __construct(private OutputInterface $output)
    {
    }

    /**
     * Start the suite only after acquiring the lock so repeat clicks cannot spawn extra Kafka clients.
     *
     * @return SuiteReport
     */
    public function runSuite(string $id): array
    {
        $this->output->writeln('BeforeAck • ' . $id);

        return (new ExperimentSuite($id))->run($this->log(...));
    }

    private function log(string $line, bool $error): void
    {
        $text = OutputFormatter::escape($line);
        $this->output->writeln($error ? '<error>' . $text . '</error>' : '  ' . $text);
    }

    /**
     * Distinguish a refused request from a completed comparison when deciding what to print.
     *
     * @param SuiteReport|null $report
     */
    public function summary(?array $report): int
    {
        if ($report === null) {
            $this->log('Essai en cours ou demande déjà traitée.', true);

            return Command::INVALID;
        }

        foreach ($report['cases'] as $case) {
            $this->output->writeln($case['label'] . ' · ' . $case['detail']);
        }
        $this->output->writeln($report['error'] ?? '<info>Doublon témoin détecté et correction validée.</info>');

        return Verdict::exitCode($report['cases']);
    }
}
