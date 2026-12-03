<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Checkout\FreeText;

use OxidEsales\PaymentBase\Adapter\ShopContextInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderException;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderRequest;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderShopQueryInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(FreeTextOrderValidator::class)]
final class FreeTextOrderValidatorTest extends TestCase
{
    private const ACTIVE_SHOP = 2;

    private FreeTextOrderShopQueryInterface&MockObject $shopQuery;

    protected function setUp(): void
    {
        $shop = $this->createStub(ShopContextInterface::class);
        $shop->method('getShopId')->willReturn(self::ACTIVE_SHOP);
        $this->shopQuery = $this->createMock(FreeTextOrderShopQueryInterface::class);
        $this->validator = new FreeTextOrderValidator($shop, $this->shopQuery);
    }

    private FreeTextOrderValidator $validator;

    public function testValidate_EverythingKnown_PassesWithoutAnswer(): void
    {
        $this->shopQuery->method('customerExists')->willReturn(true);
        $this->shopQuery->method('paymentMethodExists')->willReturn(true);
        $this->shopQuery->method('currencyIsAllowed')->willReturn(true);

        $this->validator->validate($this->request());

        $this->addToAssertionCount(1);
    }

    public function testValidate_ShopOfTheRequestIsNotTheActiveShop_IsRefusedBeforeAnyLookup(): void
    {
        $this->shopQuery->expects(self::never())->method('customerExists');

        $this->assertRefused(FreeTextOrderException::SHOP_MISMATCH, $this->request(shopId: 1));
    }

    public function testValidate_UnknownCustomer_IsRefused(): void
    {
        $this->shopQuery->method('customerExists')->with('user-1')->willReturn(false);
        $this->shopQuery->method('paymentMethodExists')->willReturn(true);
        $this->shopQuery->method('currencyIsAllowed')->willReturn(true);

        $this->assertRefused(FreeTextOrderException::CUSTOMER_UNKNOWN, $this->request());
    }

    public function testValidate_UnknownPaymentMethod_IsRefused(): void
    {
        $this->shopQuery->method('customerExists')->willReturn(true);
        $this->shopQuery->method('paymentMethodExists')->with('oxidpaypal')->willReturn(false);
        $this->shopQuery->method('currencyIsAllowed')->willReturn(true);

        $this->assertRefused(FreeTextOrderException::PAYMENT_METHOD_UNKNOWN, $this->request());
    }

    public function testValidate_CurrencyTheShopDoesNotOffer_IsRefused(): void
    {
        $this->shopQuery->method('customerExists')->willReturn(true);
        $this->shopQuery->method('paymentMethodExists')->willReturn(true);
        $this->shopQuery->method('currencyIsAllowed')->with('CHF')->willReturn(false);

        $this->assertRefused(FreeTextOrderException::CURRENCY_NOT_ALLOWED, $this->request(currency: 'CHF'));
    }

    public function testValidate_Refusal_NamesIdsAndNeverTheItemText(): void
    {
        $this->shopQuery->method('customerExists')->willReturn(false);

        try {
            $this->validator->validate($this->request());
            self::fail('expected a refusal');
        } catch (FreeTextOrderException $refused) {
            self::assertStringContainsString('user-1', $refused->getMessage());
            self::assertStringNotContainsString('Consulting', $refused->getMessage());
        }
    }

    private function assertRefused(string $errorCode, FreeTextOrderRequest $request): void
    {
        try {
            $this->validator->validate($request);
        } catch (FreeTextOrderException $refused) {
            self::assertSame($errorCode, $refused->errorCode);

            return;
        }
        self::fail('expected a FreeTextOrderException with code ' . $errorCode);
    }

    private function request(int $shopId = self::ACTIVE_SHOP, string $currency = 'EUR'): FreeTextOrderRequest
    {
        return new FreeTextOrderRequest(
            'user-1',
            $shopId,
            'oxidpaypal',
            new FreeTextOrderLine('Consulting', 1999, $currency, 1900),
            'key-1',
            'merchant_charge'
        );
    }
}
