<?php

declare(strict_types=1);

namespace App\BeforeAck;

use Symfony\Component\Process\Process;

/** Each variant keeps one private HTTP server and ledger across both worker processes. */
final class CarrierServer implements CarrierAudit
{
    private const array LEDGER_FILES = ['ledger.sqlite', 'ledger.sqlite-journal', 'ledger.sqlite-shm', 'ledger.sqlite-wal'];

    public readonly string $directory;
    private ?int $port = null;
    private readonly string $token;
    private bool $ownsDirectory = false;
    private ?CarrierAudit $ledger = null;
    private ?Process $server = null;

    public function __construct(string $topic)
    {
        if (!preg_match('/^beforeack-[a-z0-9-]+$/D', $topic)) {
            throw new \InvalidArgumentException('Nom de scénario invalide.');
        }

        $this->directory = sys_get_temp_dir() . '/' . $topic;
        $this->token = bin2hex(random_bytes(24));
    }

    /** Open the audit connection before either worker can make a purchase. */
    public function start(): void
    {
        if (!mkdir($this->directory, 0700)) {
            throw new \RuntimeException('Impossible d’isoler le transporteur de test.');
        }
        // If mkdir fails because the directory already exists, cleanup must leave it alone.
        $this->ownsDirectory = true;
        $this->ledger = new CarrierLedger($this->directory . '/ledger.sqlite');

        $this->server = $this->createServer();
        $this->server->start();
        $this->port = $this->awaitPort($this->server);
    }

    /** Let the kernel allocate a free port when both variants start together. */
    private function createServer(): Process
    {
        return new Process(
            [PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/bin/carrier.php'],
            $this->directory,
            $this->credentials() + ['BA_DIR' => $this->directory, 'PHP_CLI_SERVER_WORKERS' => false],
        );
    }

    /**
     * Pass the shared token through the environment to keep it out of command lines and proof frames.
     *
     * @return array{BA_TOKEN:string}
     */
    public function credentials(): array
    {
        return ['BA_TOKEN' => $this->token];
    }

    /** Return the port the server actually bound after startup. */
    public function port(): int
    {
        return $this->port ?? throw new \LogicException('Aucun transporteur actif.');
    }

    /** Check the child process without sending an extra HTTP request to the carrier. */
    public function isRunning(): bool
    {
        return $this->server?->isRunning() ?? false;
    }

    /**
     * Read the ledger directly so an HTTP response alone cannot establish that a purchase
     * happened.
     *
     * @return array{calls:int,purchases:int}
     */
    public function totals(string $parcel): array
    {
        $ledger = $this->ledger ?? throw new \LogicException('Aucun transporteur actif.');

        return $ledger->totals($parcel);
    }

    /** Release resources even if startup failed before the server announced its port. */
    public function close(): void
    {
        $this->server?->stop(0.25);
        $this->server = null;
        $this->port = null;

        // Close the SQLite connection before removing its files.
        $this->ledger = null;
        $this->removeOwnedDirectory();
    }

    private function removeOwnedDirectory(): void
    {
        // A later run may have claimed this path since the first call to close().
        if (!$this->ownsDirectory) {
            return;
        }
        // Leave unexpected files in place. A non-empty directory makes rmdir fail visibly.
        if (is_dir($this->directory)) {
            $this->removeLedgerFiles();
            rmdir($this->directory);
        }
        $this->ownsDirectory = false;
    }

    /** SQLite may leave journal files behind after a crash. Remove only known ledger files. */
    private function removeLedgerFiles(): void
    {
        foreach (self::LEDGER_FILES as $name) {
            $file = $this->directory . '/' . $name;
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Read the assigned port from the PHP server banner on stderr.
     * Probing a port before launch would let the other variant claim it in between.
     */
    private function awaitPort(Process $server): int
    {
        // Wait for the closing parenthesis in case the port number spans two reads.
        $port = ProcessOutput::waitFor(
            '~http://127\.0\.0\.1:(\d+)\)~',
            $server->getErrorOutput(...),
            $server->isRunning(...),
            timeoutSeconds: 4,
        );

        return (int) ($port ?? throw new \RuntimeException('Le serveur du transporteur local ne démarre pas.'));
    }
}
