<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Checkout\FreeText;

use OxidEsales\PaymentBase\Adapter\ShopContextInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextContractFactory;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderRequest;
use OxidEsales\PaymentBase\Contract\BasketSnapshot;
use OxidEsales\PaymentBase\Contract\ContractCondition;
use OxidEsales\PaymentBase\Contract\PaymentContract;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(FreeTextContractFactory::class)]
final class FreeTextContractFactoryTest extends TestCase
{
    private ContractRepositoryInterface&MockObject $contracts;

    private FreeTextContractFactory $factory;

    protected function setUp(): void
    {
        $shop = $this->createStub(ShopContextInterface::class);
        $shop->method('getShopId')->willReturn(2);
        $this->contracts = $this->createMock(ContractRepositoryInterface::class);
        $this->factory = new FreeTextContractFactory($this->contracts, $shop);
    }

    public function testCreate_MakesADraftContractOfTheCustomerAndTheShopAndSavesItOnce(): void
    {
        $this->contracts->expects(self::once())->method('save');

        $contract = $this->factory->create($this->request());

        self::assertTrue($contract->getState()->isDraft());
        self::assertSame('user-1', $contract->getUserId());
        self::assertSame(2, $contract->getShopId());
        self::assertNull($contract->getOrderId());
    }

    public function testCreate_SnapshotHoldsTheOneLineAndTheTotalsToTheCent(): void
    {
        $this->contracts->method('save');

        $snapshot = $this->factory->create($this->request())->getBasketSnapshot();

        self::assertSame(19.99, $snapshot->getTotalGross());
        self::assertSame(16.8, $snapshot->getTotalNet());
        self::assertSame(3.19, $snapshot->getTotalVat());
        self::assertSame('EUR', $snapshot->getCurrency());
        self::assertSame([], $snapshot->getDiscounts());
        self::assertSame([[
            'productId' => '',
            'title' => 'Consulting',
            'quantity' => 1,
            'unitPrice' => 19.99,
            'totalPrice' => 19.99,
            'netPrice' => 16.8,
            'vatValue' => 3.19,
            'vat' => 19.0,
        ]], $snapshot->getItems());
    }

    public function testCreate_HasTheConditionEveryProvidersCheckoutAsksFor(): void
    {
        $this->contracts->method('save');

        $contract = $this->factory->create($this->request());

        self::assertSame(
            [ContractCondition::TYPE_PAYMENT_AUTHORIZED],
            array_map(
                static fn (ContractCondition $condition): string => $condition->getType(),
                $contract->getConditions()
            )
        );
    }

    public function testCreate_KeepsLinePaymentMethodAndChannelInTheMetadata(): void
    {
        $this->contracts->method('save');

        $contract = $this->factory->create($this->request());

        self::assertSame('merchant_charge', $contract->getMetadata('channel'));
        self::assertSame('oxidpaypal', $contract->getMetadata(FreeTextContractFactory::METADATA_PAYMENT_ID));
        self::assertSame(
            ['text' => 'Consulting', 'grossMinor' => 1999, 'currency' => 'EUR', 'vatRateBasisPoints' => 1900],
            $contract->getMetadata(FreeTextContractFactory::METADATA_LINE)
        );
    }

    public function testLineOf_ContractOfTheFactory_GivesTheLineBack(): void
    {
        $this->contracts->method('save');
        $contract = $this->factory->create($this->request());

        $line = $this->factory->lineOf($contract);

        self::assertNotNull($line);
        self::assertTrue($line->equals($this->request()->line));
    }

    public function testLineOf_OrdinaryCheckoutContract_GivesNull(): void
    {
        $contract = $this->ordinaryContract();

        self::assertNull($this->factory->lineOf($contract));
    }

    public function testMatches_SameRequest_IsTrue(): void
    {
        $this->contracts->method('save');
        $contract = $this->factory->create($this->request());

        self::assertTrue($this->factory->matches($contract, $this->request()));
    }

    public function testMatches_OtherAmountOtherPaymentOrOtherCustomer_IsFalse(): void
    {
        $this->contracts->method('save');
        $contract = $this->factory->create($this->request());

        self::assertFalse($this->factory->matches($contract, $this->request(grossMinor: 2000)));
        self::assertFalse($this->factory->matches($contract, $this->request(paymentId: 'other')));
        self::assertFalse($this->factory->matches($contract, $this->request(userId: 'user-2')));
    }

    public function testMatches_OrdinaryCheckoutContract_IsFalse(): void
    {
        self::assertFalse($this->factory->matches($this->ordinaryContract(), $this->request()));
    }

    private function ordinaryContract(): PaymentContractInterface
    {
        return new PaymentContract(2, 'user-1', BasketSnapshot::fromArray([
            'items' => [],
            'totalGross' => 10.0,
            'totalNet' => 8.0,
            'totalVat' => 2.0,
            'currency' => 'EUR',
        ]));
    }

    private function request(
        int $grossMinor = 1999,
        string $paymentId = 'oxidpaypal',
        string $userId = 'user-1'
    ): FreeTextOrderRequest {
        return new FreeTextOrderRequest(
            $userId,
            2,
            $paymentId,
            new FreeTextOrderLine('Consulting', $grossMinor, 'EUR', 1900),
            'key-1',
            'merchant_charge'
        );
    }
}
