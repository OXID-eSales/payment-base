<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Checkout\FreeText;

use DateTimeImmutable;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderKeys;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderRequest;
use OxidEsales\PaymentBase\Contract\IdempotencyRecord;
use OxidEsales\PaymentBase\Repository\IdempotencyRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(FreeTextOrderKeys::class)]
final class FreeTextOrderKeysTest extends TestCase
{
    private IdempotencyRepositoryInterface&MockObject $records;

    private FreeTextOrderKeys $keys;

    protected function setUp(): void
    {
        $this->records = $this->createMock(IdempotencyRepositoryInterface::class);
        $this->keys = new FreeTextOrderKeys($this->records);
    }

    public function testClaim_NobodyHoldsTheKey_ClaimsAnInFlightRecordWithAShortLease(): void
    {
        $claimed = null;
        $this->records->expects(self::once())->method('claim')->willReturnCallback(
            function (IdempotencyRecord $record) use (&$claimed): bool {
                $claimed = $record;

                return true;
            }
        );

        self::assertTrue($this->keys->claim($this->request('key-1')));

        self::assertInstanceOf(IdempotencyRecord::class, $claimed);
        self::assertSame('free-text-order', $claimed->getOperation());
        self::assertSame('', $claimed->getOrderId());
        self::assertSame('in_flight', $claimed->getStatus());
        $lease = $claimed->getExpiresAt()->getTimestamp() - time();
        self::assertGreaterThan(200, $lease);
        self::assertLessThanOrEqual(300, $lease);
    }

    public function testClaim_SomebodyHoldsTheKey_IsNotClaimed(): void
    {
        $this->records->method('claim')->willReturn(false);

        self::assertFalse($this->keys->claim($this->request('key-1')));
    }

    public function testClaim_TheStoredKeyIsAHashOfCustomerAndKey_AndFitsTheColumn(): void
    {
        $keysSeen = [];
        $this->records->method('claim')->willReturnCallback(
            function (IdempotencyRecord $record) use (&$keysSeen): bool {
                $keysSeen[] = $record->getKey();

                return true;
            }
        );

        $this->keys->claim($this->request('key-1', 'user-1'));
        $this->keys->claim($this->request('key-1', 'user-2'));
        $this->keys->claim($this->request(str_repeat('k', 128), 'user-1'));

        self::assertNotSame($keysSeen[0], $keysSeen[1], 'two customers may use the same key');
        self::assertStringStartsWith('free-text-order:', $keysSeen[0]);
        self::assertStringNotContainsString('user-1', $keysSeen[0], 'no customer id in the key');
        foreach ($keysSeen as $key) {
            self::assertLessThanOrEqual(128, strlen($key));
        }
    }

    public function testOrderIdOf_CompletedRecord_GivesTheOrderId(): void
    {
        $this->records->method('findByKey')->willReturn($this->record('order-1', 'completed'));

        self::assertSame('order-1', $this->keys->orderIdOf($this->request('key-1')));
    }

    public function testOrderIdOf_InFlightRecord_GivesNull(): void
    {
        $this->records->method('findByKey')->willReturn($this->record('', 'in_flight'));

        self::assertNull($this->keys->orderIdOf($this->request('key-1')));
    }

    public function testOrderIdOf_NoRecord_GivesNull(): void
    {
        $this->records->method('findByKey')->willReturn(null);

        self::assertNull($this->keys->orderIdOf($this->request('key-1')));
    }

    public function testComplete_SavesTheOrderIdWithALongRetention(): void
    {
        $saved = null;
        $this->records->expects(self::once())->method('save')->willReturnCallback(
            function (IdempotencyRecord $record) use (&$saved): void {
                $saved = $record;
            }
        );

        $this->keys->complete($this->request('key-1'), 'order-1');

        self::assertInstanceOf(IdempotencyRecord::class, $saved);
        self::assertSame('order-1', $saved->getOrderId());
        self::assertSame('completed', $saved->getStatus());
        self::assertGreaterThan(time() + 360 * 86400, $saved->getExpiresAt()->getTimestamp());
    }

    public function testRelease_SavesAnAlreadyExpiredRecordSoTheNextClaimGoesThrough(): void
    {
        $saved = null;
        $this->records->expects(self::once())->method('save')->willReturnCallback(
            function (IdempotencyRecord $record) use (&$saved): void {
                $saved = $record;
            }
        );

        $this->keys->release($this->request('key-1'));

        self::assertInstanceOf(IdempotencyRecord::class, $saved);
        self::assertSame('released', $saved->getStatus());
        self::assertLessThan(time(), $saved->getExpiresAt()->getTimestamp());
    }

    public function testCompleteAndClaim_UseTheSameRecordId(): void
    {
        $ids = [];
        $this->records->method('claim')->willReturnCallback(
            function (IdempotencyRecord $record) use (&$ids): bool {
                $ids[] = $record->getId();

                return true;
            }
        );
        $this->records->method('save')->willReturnCallback(
            function (IdempotencyRecord $record) use (&$ids): void {
                $ids[] = $record->getId();
            }
        );

        $this->keys->claim($this->request('key-1'));
        $this->keys->complete($this->request('key-1'), 'order-1');

        self::assertSame($ids[0], $ids[1]);
    }

    private function record(string $orderId, string $status): IdempotencyRecord
    {
        $now = new DateTimeImmutable();

        return new IdempotencyRecord('id', 'key', $orderId, 'free-text-order', $status, $now, $now->modify('+1 day'));
    }

    private function request(string $key, string $userId = 'user-1'): FreeTextOrderRequest
    {
        return new FreeTextOrderRequest(
            $userId,
            1,
            'oxidpaypal',
            new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900),
            $key,
            'merchant_charge'
        );
    }
}
