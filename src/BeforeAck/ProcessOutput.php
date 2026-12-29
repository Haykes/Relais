<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Poll the HTTP server on stderr and the workers on stdout using the same timeout rules. */
final class ProcessOutput
{
    /**
     * Symfony returns accumulated output. A partial line remains available until its terminator arrives.
     * Return the first capture or null if the process exits or the deadline passes without a match.
     *
     * @param string $pattern The first capture contains the complete signal.
     * @param callable():string $read
     * @param callable():bool $running
     */
    public static function waitFor(string $pattern, callable $read, callable $running, int $timeoutSeconds): ?string
    {
        $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;
        do {
            // Read once more after observing exit. The final frame may have arrived just before it.
            $alive = $running();
            if (preg_match($pattern, $read(), $matches)) {
                return $matches[1];
            }
            if (!$alive) {
                return null;
            }
            usleep(40_000);
        } while (hrtime(true) < $deadline);

        return null;
    }
}
