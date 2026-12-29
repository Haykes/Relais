<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Kafka\ConsumerFactory;
use App\Kafka\GroupPosition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;

final class GroupPositionTest extends TestCase
{
    /** @param list<TopicPartition> $response */
    private function observer(array $response): GroupPosition
    {
        $client = $this->createMock(KafkaConsumer::class);
        $client->expects(self::never())->method('subscribe');
        $client->expects(self::once())->method('getCommittedOffsets')->willReturn($response);
        $factory = $this->createMock(ConsumerFactory::class);
        $factory->expects(self::once())->method('consumer')->with('groupe-test')->willReturn($client);

        return new GroupPosition('laboratoire', 'groupe-test', $factory);
    }

    public function testZeroIsARealOffsetAndOnlyInvalidMeansNoCommit(): void
    {
        $absent = $this->observer([new TopicPartition('laboratoire', 0, -1001)]);
        $first = $this->observer([new TopicPartition('laboratoire', 0, 0)]);
        self::assertNull($absent->committed());
        self::assertSame(0, $first->committed());
    }

    /** @return iterable<string,array{list<TopicPartition>}> */
    public static function ambiguousResponses(): iterable
    {
        yield 'réponse vide' => [[]];
        yield 'autre topic' => [[new TopicPartition('autre', 0, 1)]];
        yield 'autre partition' => [[new TopicPartition('laboratoire', 1, 1)]];
        yield 'offset négatif inattendu' => [[new TopicPartition('laboratoire', 0, -2)]];
        yield 'deux positions' => [[new TopicPartition('laboratoire', 0, 1), new TopicPartition('laboratoire', 1, 2)]];
    }

    /** @param list<TopicPartition> $positions */
    #[DataProvider('ambiguousResponses')]
    public function testUnrelatedOffsetsCannotProveACommit(array $positions): void
    {
        $observer = $this->observer($positions);
        $this->expectException(\RuntimeException::class);
        $observer->committed();
    }
}
