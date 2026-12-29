<?php

declare(strict_types=1);

namespace App\Command;

use App\Messenger\QuarantineHistory;
use App\Messenger\RejectionReason;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Inspect rejections while the worker is offline. This command never joins the group or
 * republishes a record.
 *
 * @phpstan-import-type RejectionSummary from QuarantineHistory
 */
#[AsCommand(name: 'relais:quarantine', description: 'Affiche les 20 derniers rejets Kafka sans exposer les articles.')]
final class QuarantineCommand extends Command
{
    public function __construct(private readonly QuarantineHistory $history)
    {
        parent::__construct();
    }

    /** Read the metadata projection so inspecting a rejection cannot print its payload. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rows = array_map($this->row(...), $this->history->recent());
        if ($rows === []) {
            $io->writeln('Aucun message en quarantaine.');
        } else {
            $io->table(['Dernier rejet (UTC)', 'Topic', 'Partition', 'Offset', 'Motif'], $rows);
        }

        return self::SUCCESS;
    }

    /**
     * Keep the rest of the table readable if a newer worker wrote an unfamiliar reason code.
     *
     * @param RejectionSummary $item
     * @return array{string,string,int,int,string}
     */
    private function row(array $item): array
    {
        return [
            $item['last_seen_at'],
            $item['topic'],
            $item['partition_id'],
            $item['kafka_offset'],
            RejectionReason::tryFrom($item['reason'])?->label() ?? 'Motif inconnu',
        ];
    }
}
