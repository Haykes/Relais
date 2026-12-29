<?php

declare(strict_types=1);

namespace App\Command;

use App\Erp\DeliveryPublisher;
use App\Erp\Heartbeat;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Drain the PostgreSQL outbox in a separate process so an HTTP request never waits for Kafka. */
#[AsCommand(name: 'relais:publish', description: 'Envoie les changements validés vers Kafka.')]
final class PublishCommand extends Command
{
    private bool $stopping = false;

    public function __construct(
        private readonly DeliveryPublisher $publisher,
        private readonly Heartbeat $heartbeat,
    ) {
        parent::__construct();
    }

    private function stop(): void
    {
        // Let the active publication finish its database transaction before exiting.
        $this->stopping = true;
    }

    /**
     * Back off after a failed publication. A failed heartbeat propagates immediately so the
     * supervisor can restart the process.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->listenForShutdown();

        while (!$this->stopping) {
            $this->heartbeat->tick('publisher');

            try {
                if (!$this->publisher->publishOne()) {
                    // Pause when no delivery is ready or all eligible rows are locked.
                    usleep(400_000);
                }
            } catch (\RuntimeException|\RdKafka\Exception $e) {
                $output->writeln('Publication impossible, reprise dans 4 secondes. ' . $e::class);
                sleep(4);
            }
        }

        return self::SUCCESS;
    }

    /** Handle both a Docker stop request and a keyboard interrupt at the next loop boundary. */
    private function listenForShutdown(): void
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, $this->stop(...));
        pcntl_signal(SIGINT, $this->stop(...));
    }
}
