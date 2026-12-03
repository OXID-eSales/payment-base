<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Adapter;

use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\PaymentBase\Adapter\Exception\ShopOrderException;
use OxidEsales\PaymentBase\Adapter\FreeTextWritableOrderInterface;
use OxidEsales\PaymentBase\Adapter\OrderShippingAddressCopier;
use OxidEsales\PaymentBase\Adapter\OxidFreeTextEarlyOrderWriter;
use OxidEsales\PaymentBase\Adapter\Request\CreateOrderRequest;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextContractFactoryInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WritableOrderDouble extends Order implements FreeTextWritableOrderInterface
{
    /** @var list<array{User, FreeTextOrderLine, string}> */
    public array $written = [];

    public int $saves = 0;

    public ?RuntimeException $failWith = null;

    public function writeFreeTextLine(User $user, FreeTextOrderLine $line, string $paymentId): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
        $this->written[] = [$user, $line, $paymentId];
    }

    public function getId(): ?string
    {
        return 'order-1';
    }

    public function getFieldData(string $field): mixed
    {
        return match ($field) {
            'oxordernr' => '1001',
            'oxorderdate' => '2026-12-03 10:00:00',
            'oxbillfname' => 'Ada',
            'oxbilllname' => 'Lovelace',
            default => '',
        };
    }

    public function save(): mixed
    {
        $this->saves++;

        return true;
    }
}

final class OrderWithoutTheExtension extends Order
{
}

final class UserDouble extends User
{
    public function getId(): ?string
    {
        return 'user-1';
    }
}

final class TestableFreeTextWriter extends OxidFreeTextEarlyOrderWriter
{
    public ?Order $order = null;

    public ?User $user = null;

    protected function newOrder(): Order
    {
        return $this->order ?? new Order();
    }

    protected function loadUser(string $userId): ?User
    {
        return $this->user;
    }
}

#[CoversClass(OxidFreeTextEarlyOrderWriter::class)]
final class OxidFreeTextEarlyOrderWriterTest extends TestCase
{
    private FreeTextContractFactoryInterface&MockObject $factory;

    private WritableOrderDouble $order;

    private TestableFreeTextWriter $writer;

    protected function setUp(): void
    {
        $this->factory = $this->createMock(FreeTextContractFactoryInterface::class);
        $summary = $this->createStub(ThrowableSummaryInterface::class);
        $summary->method('fromThrowable')->willReturn(['class' => RuntimeException::class]);
        $this->order = new WritableOrderDouble();
        $this->writer = new TestableFreeTextWriter($this->factory, new OrderShippingAddressCopier(), $summary);
        $this->writer->order = $this->order;
        $this->writer->user = new UserDouble();
    }

    public function testWrite_ContractWithALine_WritesThePaymentMethodOfTheRequestAndAnswersTheOrder(): void
    {
        $line = new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900);
        $contract = $this->contract(null);
        $this->factory->method('lineOf')->with($contract)->willReturn($line);

        $response = $this->writer->write($contract, $this->request());

        self::assertCount(1, $this->order->written);
        self::assertSame($line, $this->order->written[0][1]);
        self::assertSame('oxidpaypal', $this->order->written[0][2]);
        self::assertSame('order-1', $response->orderId);
        self::assertSame(1001, $response->orderNumber);
        self::assertSame('user-1', $response->userId);
        self::assertSame(19.99, $response->totalAmount);
        self::assertSame('EUR', $response->currency);
        self::assertSame('NOT_FINISHED', $response->status);
        self::assertSame('oxidpaypal', $response->paymentId);
    }

    public function testWrite_CopiesTheBillingAddressToTheShippingAddressAndSavesTheOrderOnce(): void
    {
        $this->factory->method('lineOf')->willReturn(new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900));

        $this->writer->write($this->contract(null), $this->request());

        self::assertSame(1, $this->order->saves);
        self::assertSame('Ada', $this->order->oxorder__oxdelfname->value);
        self::assertSame('Lovelace', $this->order->oxorder__oxdellname->value);
    }

    public function testWrite_ContractWithoutALine_IsRefused(): void
    {
        $this->factory->method('lineOf')->willReturn(null);

        $this->assertRefused('free_text_line_missing', $this->contract(null));
        self::assertSame([], $this->order->written);
    }

    public function testWrite_ContractThatHasAnOrder_IsRefusedNotRewritten(): void
    {
        $this->factory->method('lineOf')->willReturn(new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900));

        $this->assertRefused('free_text_order_not_rewritable', $this->contract('order-0'));
        self::assertSame([], $this->order->written);
    }

    public function testWrite_UnknownUser_IsRefused(): void
    {
        $this->factory->method('lineOf')->willReturn(new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900));
        $this->writer->user = null;

        $this->assertRefused('user_not_found', $this->contract(null));
    }

    public function testWrite_OrderClassWithoutTheExtension_IsRefused(): void
    {
        $this->factory->method('lineOf')->willReturn(new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900));
        $this->writer->order = new OrderWithoutTheExtension();

        $this->assertRefused('free_text_order_unsupported', $this->contract(null));
    }

    public function testWrite_CoreRefusesAWrite_IsWrappedWithoutTheCoreMessage(): void
    {
        $this->factory->method('lineOf')->willReturn(new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900));
        $this->order->failWith = new RuntimeException('SQL with the customer ada@example.com');

        try {
            $this->writer->write($this->contract(null), $this->request());
            self::fail('a failed write must be refused');
        } catch (ShopOrderException $refused) {
            self::assertSame('unexpected_error', $refused->getErrorCode());
            self::assertStringNotContainsString('ada@example.com', $refused->getMessage());
            self::assertSame($this->order->failWith, $refused->getPrevious());
        }
    }

    private function assertRefused(string $errorCode, PaymentContractInterface $contract): void
    {
        try {
            $this->writer->write($contract, $this->request());
        } catch (ShopOrderException $refused) {
            self::assertSame($errorCode, $refused->getErrorCode());

            return;
        }
        self::fail('expected a ShopOrderException with code ' . $errorCode);
    }

    private function contract(?string $orderId): PaymentContractInterface
    {
        $contract = $this->createStub(PaymentContractInterface::class);
        $contract->method('getId')->willReturn('contract-1');
        $contract->method('getUserId')->willReturn('user-1');
        $contract->method('getOrderId')->willReturn($orderId);

        return $contract;
    }

    private function request(): CreateOrderRequest
    {
        return new CreateOrderRequest(
            sessionId: 'free-text:contract-1',
            userId: 'user-1',
            paymentId: 'oxidpaypal',
            metadata: ['contract_id' => 'contract-1'],
            initialStatus: 'NOT_FINISHED',
        );
    }
}
