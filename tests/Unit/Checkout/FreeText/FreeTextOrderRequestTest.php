<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Checkout\FreeText;

use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderException;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FreeTextOrderRequest::class)]
final class FreeTextOrderRequestTest extends TestCase
{
    public function testConstruct_CompleteRequest_KeepsEveryValue(): void
    {
        $line = new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900);

        $request = new FreeTextOrderRequest('user-1', 3, 'oxidpaypal', $line, 'renewal-2026-12', 'merchant_charge');

        self::assertSame('user-1', $request->userId);
        self::assertSame(3, $request->shopId);
        self::assertSame('oxidpaypal', $request->paymentId);
        self::assertSame($line, $request->line);
        self::assertSame('renewal-2026-12', $request->idempotencyKey);
        self::assertSame('merchant_charge', $request->channel);
    }

    #[DataProvider('incompleteRequests')]
    public function testConstruct_AnEmptyField_IsRefusedAndNamed(
        string $userId,
        int $shopId,
        string $paymentId,
        string $key,
        string $channel,
        string $field
    ): void {
        try {
            new FreeTextOrderRequest($userId, $shopId, $paymentId, $this->line(), $key, $channel);
            self::fail('an incomplete request must be refused');
        } catch (FreeTextOrderException $refused) {
            self::assertSame(FreeTextOrderException::REQUEST_INCOMPLETE, $refused->errorCode);
            self::assertStringContainsString($field, $refused->getMessage());
        }
    }

    /** @return array<string, array{string, int, string, string, string, string}> */
    public static function incompleteRequests(): array
    {
        return [
            'no customer' => ['', 1, 'pay', 'key', 'ch', 'userId'],
            'no shop' => ['u', 0, 'pay', 'key', 'ch', 'shopId'],
            'no payment method' => ['u', 1, '', 'key', 'ch', 'paymentId'],
            'no key' => ['u', 1, 'pay', '', 'ch', 'idempotencyKey'],
            'no channel' => ['u', 1, 'pay', 'key', '', 'channel'],
        ];
    }

    public function testConstruct_KeyOf128Characters_IsAcceptedAndOneMoreIsRefused(): void
    {
        $request = new FreeTextOrderRequest('u', 1, 'pay', $this->line(), str_repeat('k', 128), 'ch');
        self::assertSame(128, strlen($request->idempotencyKey));

        try {
            new FreeTextOrderRequest('u', 1, 'pay', $this->line(), str_repeat('k', 129), 'ch');
            self::fail('a key above 128 characters must be refused');
        } catch (FreeTextOrderException $refused) {
            self::assertSame(FreeTextOrderException::IDEMPOTENCY_KEY_TOO_LONG, $refused->errorCode);
        }
    }

    private function line(): FreeTextOrderLine
    {
        return new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900);
    }
}
