<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use DateTimeImmutable;
use OxidEsales\PaymentBase\Contract\IdempotencyRecord;
use OxidEsales\PaymentBase\Repository\IdempotencyRepositoryInterface;

/**
 * `oe_payments_idempotency` as the key store of free-text orders (no schema change).
 *
 * The stored key is a hash of customer and caller key: the caller's key is free text and may carry anything, and the
 * column holds 128 characters. In flight a record lives five minutes, so a request that died between the claim and its
 * order frees the key by itself. With an order it lives a year; the replay of a renewal or a double click needs it
 * that long and not longer (the table cleans expired rows itself).
 *
 * @since 1.9.0
 */
final class FreeTextOrderKeys implements FreeTextOrderKeysInterface
{
    public const OPERATION = 'free-text-order';

    private const STATUS_IN_FLIGHT = 'in_flight';

    private const STATUS_COMPLETED = 'completed';

    private const STATUS_RELEASED = 'released';

    private const IN_FLIGHT_LEASE = '+5 minutes';

    private const RETENTION = '+1 year';

    public function __construct(private readonly IdempotencyRepositoryInterface $records)
    {
    }

    public function claim(FreeTextOrderRequest $request): bool
    {
        $now = new DateTimeImmutable();

        return $this->records->claim(
            $this->record($request, '', self::STATUS_IN_FLIGHT, $now, $now->modify(self::IN_FLIGHT_LEASE)),
            $now
        );
    }

    public function orderIdOf(FreeTextOrderRequest $request): ?string
    {
        $record = $this->records->findByKey($this->keyOf($request));
        if ($record === null || $record->getStatus() !== self::STATUS_COMPLETED || $record->getOrderId() === '') {
            return null;
        }

        return $record->getOrderId();
    }

    public function complete(FreeTextOrderRequest $request, string $orderId): void
    {
        $now = new DateTimeImmutable();

        $expiresAt = $now->modify(self::RETENTION);

        $this->records->save($this->record($request, $orderId, self::STATUS_COMPLETED, $now, $expiresAt));
    }

    public function release(FreeTextOrderRequest $request): void
    {
        $now = new DateTimeImmutable();

        $this->records->save($this->record($request, '', self::STATUS_RELEASED, $now, $now->modify('-1 second')));
    }

    private function record(
        FreeTextOrderRequest $request,
        string $orderId,
        string $status,
        DateTimeImmutable $now,
        DateTimeImmutable $expiresAt
    ): IdempotencyRecord {
        $key = $this->keyOf($request);

        return new IdempotencyRecord(md5($key), $key, $orderId, self::OPERATION, $status, $now, $expiresAt);
    }

    private function keyOf(FreeTextOrderRequest $request): string
    {
        return self::OPERATION . ':' . hash('sha256', $request->userId . "\0" . $request->idempotencyKey);
    }
}
