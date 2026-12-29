<?php

declare(strict_types=1);

use App\BeforeAck\RunStore;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';

$store = new RunStore();
$stopping = false;
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static function () use (&$stopping): void {
    $stopping = true;
});

// Finish the active experiment on SIGTERM, then stop picking up new tickets.
while (!$stopping) {
    $store->heartbeat();
    try {
        $ticket = $store->pending();
    } catch (UnexpectedValueException $error) {
        // Leave the damaged request for inspection. The status endpoint also reports it.
        fwrite(STDERR, $error->getMessage() . "\n");
        sleep(5);
        continue;
    }

    if ($ticket === null) {
        usleep(650_000);
        continue;
    }
    try {
        $run = new Process([PHP_BINARY, 'bin/console', 'beforeack:run', '--ticket=' . $ticket, '--no-ansi'], dirname(__DIR__));
        $run->setTimeout(155);
        $run->start(static function (string $type, string $line): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $line);
        });
        // Keep the supervisor visible to the UI even while the child waits for a rebalance.
        while ($run->isRunning()) {
            $store->heartbeat();
            $run->checkTimeout();
            usleep(350_000);
        }
        $run->wait();
    } catch (Throwable $e) {
        fwrite(STDERR, 'Vérification BeforeAck interrompue. ' . $e->getMessage() . "\n");
    } finally {
        // Release only this ticket if the child failed before it could claim it.
        $store->cancelPending($ticket);
    }
}
