<?php

declare(strict_types=1);

namespace App\Tests\BeforeAck;

use App\BeforeAck\ProcessOutput;
use PHPUnit\Framework\TestCase;

/** Check frame boundaries when the process exits between reads. */
final class ProcessOutputTest extends TestCase
{
    /** A final frame can span two reads just as the process exits. */
    public function testTheFinalReadCompletesAPartialFrameAfterExit(): void
    {
        $output = new \ArrayIterator(['BA replay {"offset":1', "BA replay {\"offset\":12}\n"]);
        $line = ProcessOutput::waitFor(
            '/^BA replay (.+)\n/m',
            static function () use ($output): string {
                $text = $output->current();
                $output->next();

                return $text;
            },
            static fn (): bool => $output->key() === 0,
            timeoutSeconds: 2,
        );

        self::assertSame('{"offset":12}', $line);
        self::assertFalse($output->valid());
    }

    public function testAnUnterminatedFrameAtExitIsNeverAProof(): void
    {
        $line = ProcessOutput::waitFor(
            '/^BA second (.+)\n/m',
            static fn (): string => "BA replay {}\nBA second {\"offset\":8}",
            static fn (): bool => false,
            timeoutSeconds: 2,
        );

        self::assertNull($line);
    }
}
