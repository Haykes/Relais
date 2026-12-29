<?php

declare(strict_types=1);

namespace App\BeforeAck;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Run a manual comparison or claim a web request on behalf of the supervisor. */
#[AsCommand(name: 'beforeack:run', description: 'Vérifie la reprise réelle de deux workers après un achat et avant le commit Kafka.')]
final class RunCommand extends Command
{
    public function __construct(private readonly RunExecutor $executor)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('ticket', null, InputOption::VALUE_REQUIRED, 'Demande web prise en charge par le superviseur.');
    }

    /** Defer all Kafka and carrier setup until the store accepts this request. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $console = new RunConsole($output);

        return $console->summary(
            $this->executor->run($this->ticket($input), $console->runSuite(...)),
        );
    }

    /** A manual invocation omits the option. The supervisor must provide a string. */
    private function ticket(InputInterface $input): ?string
    {
        $ticket = $input->getOption('ticket');

        return match (true) {
            $ticket === null => null,
            is_string($ticket) => $ticket,
            default => throw new \InvalidArgumentException('Ticket incorrect.'),
        };
    }
}
