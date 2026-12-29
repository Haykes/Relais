<?php

declare(strict_types=1);

namespace App\Tests\BeforeAck;

use App\BeforeAck\BuyLabel;
use App\BeforeAck\CarrierLedger;
use App\BeforeAck\HttpCarrier;
use App\BeforeAck\LabelPurchase;
use App\BeforeAck\Variant;
use App\Tests\RecordFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Exercise the carrier contract across retries, conflicting keys and process restarts. */
final class CarrierTest extends TestCase
{
    private const array ORDER = ['order' => 'C-180', 'parcel' => 'P-42', 'operation' => 'initial'];

    public function testReplayReturnsTheOriginalLabelForTheSameParcel(): void
    {
        $carrier = new CarrierLedger(':memory:');
        $handler = new BuyLabel($carrier, Variant::Fixed);
        $record = RecordFixture::fromPayload(self::ORDER, 'test', 0, 0, 'P-42');

        $initial = $handler($record);
        self::assertSame($initial, $handler($record));
        self::assertSame(['calls' => 2, 'purchases' => 1], $carrier->totals('P-42'));
    }

    public function testLedgerSurvivesRestartAndRejectsConflictingReuse(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ba-test-');
        self::assertIsString($file);
        $second = LabelPurchase::fromArray(['parcel' => 'P-43'] + self::ORDER);
        try {
            $first = (new CarrierLedger($file))->buy(LabelPurchase::fromArray(self::ORDER), 'key');
            $again = new CarrierLedger($file);
            self::assertSame($first, $again->buy(LabelPurchase::fromArray(array_reverse(self::ORDER, true)), 'key'));
            self::assertSame(['calls' => 2, 'purchases' => 1], $again->totals('P-42'));
            try {
                $again->buy($second, 'key');
                self::fail('Réutilisation incohérente de la clé acceptée.');
            } catch (\DomainException) {
                self::assertSame(['calls' => 0, 'purchases' => 0], $again->totals('P-43'));
            }
            self::assertNotSame($first, $again->buy($second, 'other'));
        } finally {
            unset($again);
            unlink($file);
        }
    }

    public function testRejectedCallsLeaveNoTraceAndTheNextPurchaseCanProceed(): void
    {
        $carrier = new CarrierLedger(':memory:');
        $initial = LabelPurchase::fromArray(self::ORDER);
        $replacement = LabelPurchase::fromArray(['operation' => 'replacement'] + self::ORDER);
        try {
            $carrier->buy($initial, '  ');
            self::fail('Clé vide acceptée.');
        } catch (\InvalidArgumentException) {
            self::assertSame(['calls' => 0, 'purchases' => 0], $carrier->totals('P-42'));
        }

        $label = $carrier->buy($initial, 'initial');
        try {
            $carrier->buy($replacement, 'initial');
            self::fail('Une clé ne peut pas désigner deux opérations sur le même colis.');
        } catch (\DomainException) {
            self::assertSame(['calls' => 1, 'purchases' => 1], $carrier->totals('P-42'));
        }

        self::assertNotSame($label, $carrier->buy($replacement, 'replacement'));
        self::assertSame(['calls' => 2, 'purchases' => 2], $carrier->totals('P-42'));
    }

    #[TestWith([202, 7])]
    #[TestWith([206, 7])]
    #[TestWith([200, '7'])]
    #[TestWith([200, 0])]
    #[TestWith([200, null])]
    public function testOnlyADefinitiveResponseAndARealLabelConfirmThePurchase(int $status, mixed $label): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('toArray')->willReturn(['label' => $label]);
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($response);

        $this->expectException(\UnexpectedValueException::class);
        (new HttpCarrier($client))->buy(LabelPurchase::fromArray(self::ORDER), 'initial');
    }

    public function testFixedHandlerReusesTheBusinessKeyAcrossOffsetsAndSeparatesParcels(): void
    {
        $keys = [];
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn(['label' => 1]);
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects(self::exactly(6))->method('request')->willReturnCallback(
            static function (string $method, string $url, array $options) use (&$keys, $response) {
                self::assertSame('POST', $method);
                self::assertSame('/labels', $url);
                self::assertIsArray($options['headers']);
                $keys[] = $options['headers']['Idempotency-Key'];

                return $response;
            }
        );
        $first = RecordFixture::fromPayload(self::ORDER, 'test', 0, 0, 'P-42');
        $carrier = new HttpCarrier($client);
        $legacy = new BuyLabel($carrier, Variant::Legacy);
        $legacy($first);
        $legacy($first);
        $fixed = new BuyLabel($carrier, Variant::Fixed);
        $fixed($first);
        $fixed(RecordFixture::fromPayload(self::ORDER, 'test', 0, 1, 'P-42'));
        $fixed(RecordFixture::fromPayload(['parcel' => 'P-43'] + self::ORDER, 'test', 0, 2, 'P-43'));
        $fixed(RecordFixture::fromPayload(['operation' => 'replacement'] + self::ORDER, 'test', 0, 3, 'P-42'));

        self::assertNotSame($keys[0], $keys[1]);
        self::assertSame($keys[2], $keys[3]);
        self::assertNotSame($keys[2], $keys[4]);
        self::assertNotSame($keys[2], $keys[5]);
    }
}
