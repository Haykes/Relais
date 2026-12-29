<?php

declare(strict_types=1);

namespace App\Tests\BeforeAck;

use App\BeforeAck\BuyLabel;
use App\BeforeAck\DeliveryProof;
use App\BeforeAck\HttpCarrier;
use App\BeforeAck\LabelPurchase;
use App\BeforeAck\Variant;
use App\BeforeAck\WorkerProbe;
use App\Tests\RecordFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Worker;

/** Check the carrier contract and Messenger event ordering without starting a Kafka broker. */
final class WorkerProbeTest extends TestCase
{
    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidPurchases(): iterable
    {
        yield 'commande vide' => [['order' => '']];
        yield 'champ mal typé' => [['parcel' => 42]];
        yield 'clé ambiguë' => [['operation' => 'initial/2']];
        yield 'champ inconnu' => [['unexpected' => 'value']];
        yield 'champ sans valeur' => [['operation' => null]];
    }

    /** @param array<string,mixed> $invalid */
    #[DataProvider('invalidPurchases')]
    public function testTheMessageMustMatchTheCarrierContract(array $invalid): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LabelPurchase::fromArray($invalid + (new LabelPurchase('C-180', 'P-42', 'initial'))->payload());
    }

    public function testWrongKafkaKeyCannotCauseAnExternalCall(): void
    {
        $client = new MockHttpClient();
        $handler = new BuyLabel(new HttpCarrier($client), Variant::Fixed);
        $purchase = new LabelPurchase('C-180', 'P-42', 'initial');
        try {
            $handler(RecordFixture::fromPayload($purchase->payload(), 'test', 0, 7, 'P-43'));
            self::fail('La clé du colis devait être contrôlée.');
        } catch (\UnexpectedValueException) {
            self::assertSame(0, $client->getRequestsCount());
        }
    }

    public function testMissingLabelIsNeverReportedAsAConfirmedPurchase(): void
    {
        $client = new MockHttpClient(new JsonMockResponse(['label' => 0]));
        $handler = new BuyLabel(new HttpCarrier($client), Variant::Fixed);
        $purchase = new LabelPurchase('C-180', 'P-42', 'initial');
        $this->expectException(\UnexpectedValueException::class);
        $handler(RecordFixture::fromPayload($purchase->payload(), 'test', 0, 7, 'P-42'));
    }

    public function testASecondOperationOnTheSameParcelCannotProveReplay(): void
    {
        $purchase = new LabelPurchase('C-180', 'P-42', 'initial');
        $other = new LabelPurchase('C-180', 'P-42', 'replacement');
        $record = RecordFixture::fromPayload($other->payload(), 'test', 0, 0, 'P-42');
        $line = substr(DeliveryProof::frame('replay', $record), strlen('BA replay '));

        $this->expectException(\UnexpectedValueException::class);
        DeliveryProof::decode($line, 'test', (int) getmypid(), $purchase);
    }

    public function testReplayProofIsWrittenOnceOnlyAfterTheWorkerResumes(): void
    {
        $output = fopen('php://temp', 'w+');
        self::assertIsResource($output);
        $events = new EventDispatcher();
        $events->addSubscriber(new WorkerProbe(false, $output));
        $worker = new Worker([], new MessageBus(), $events);
        $purchase = new LabelPurchase('C-180', 'P-42', 'initial');
        $record = RecordFixture::fromPayload($purchase->payload(), 'test', 0, 7, 'P-42');
        $events->dispatch(new WorkerMessageHandledEvent(new Envelope($record), 'beforeack'));
        $events->dispatch(new WorkerRunningEvent($worker, true));
        self::assertSame(0, ftell($output));
        $events->dispatch(new WorkerRunningEvent($worker, false));
        $events->dispatch(new WorkerRunningEvent($worker, false));
        rewind($output);
        $frame = (string) stream_get_contents($output);
        fclose($output);
        self::assertStringStartsWith('BA replay ', $frame);
        $line = substr($frame, strlen('BA replay '));
        $proof = DeliveryProof::decode($line, 'test', (int) getmypid(), $purchase);
        self::assertSame(7, $proof->offset);
        $this->expectException(\UnexpectedValueException::class);
        DeliveryProof::decode($line, 'another-topic', (int) getmypid(), $purchase);
    }
}
