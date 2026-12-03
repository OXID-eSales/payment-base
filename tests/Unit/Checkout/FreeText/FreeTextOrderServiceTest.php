<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Checkout\FreeText;

use OxidEsales\PaymentBase\Checkout\Context\HeadlessCheckoutScopeInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextContractFactoryInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderException;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderKeysInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderRequest;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderService;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderValidatorInterface;
use OxidEsales\PaymentBase\Contract\ContractTerminationServiceInterface;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Contract\TerminationOutcome;
use OxidEsales\PaymentBase\EventSystem\Event\Contract\ContractDraftCompletedEvent;
use OxidEsales\PaymentBase\EventSystem\Handler\HandlerInterface;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(FreeTextOrderService::class)]
final class FreeTextOrderServiceTest extends TestCase
{
    private FreeTextOrderValidatorInterface&MockObject $validator;
    private FreeTextOrderKeysInterface&MockObject $keys;
    private FreeTextContractFactoryInterface&MockObject $factory;
    private HandlerInterface&MockObject $earlyOrderHandler;
    private ContractRepositoryInterface&MockObject $contracts;
    private ContractTerminationServiceInterface&MockObject $terminations;
    private HeadlessCheckoutScopeInterface&MockObject $scope;
    private LoggerInterface&MockObject $logger;
    private FreeTextOrderService $service;

    protected function setUp(): void
    {
        $this->validator = $this->createMock(FreeTextOrderValidatorInterface::class);
        $this->keys = $this->createMock(FreeTextOrderKeysInterface::class);
        $this->factory = $this->createMock(FreeTextContractFactoryInterface::class);
        $this->earlyOrderHandler = $this->createMock(HandlerInterface::class);
        $this->contracts = $this->createMock(ContractRepositoryInterface::class);
        $this->terminations = $this->createMock(ContractTerminationServiceInterface::class);
        $this->scope = $this->createMock(HeadlessCheckoutScopeInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $summary = $this->createStub(ThrowableSummaryInterface::class);
        $summary->method('fromThrowable')->willReturn(['class' => RuntimeException::class]);

        $this->service = new FreeTextOrderService(
            $this->validator,
            $this->keys,
            $this->factory,
            $this->earlyOrderHandler,
            $this->contracts,
            $this->terminations,
            $this->scope,
            $this->logger,
            $summary,
        );
    }

    public function testOpen_InvalidRequest_WritesNothing(): void
    {
        $this->validator->method('validate')->willThrowException(
            new FreeTextOrderException(FreeTextOrderException::CUSTOMER_UNKNOWN, 'unknown')
        );
        $this->keys->expects(self::never())->method('claim');
        $this->factory->expects(self::never())->method('create');
        $this->earlyOrderHandler->expects(self::never())->method('handle');
        $this->scope->expects(self::never())->method('enter');

        try {
            $this->service->open($this->request());
            self::fail('an invalid request must be refused');
        } catch (FreeTextOrderException $refused) {
            self::assertSame(FreeTextOrderException::CUSTOMER_UNKNOWN, $refused->errorCode);
        }
    }

    public function testOpen_NewKey_OpensOneContractThroughTheEarlyOrderHandlerAndCompletesTheKey(): void
    {
        $request = $this->request();
        $draft = $this->contract('contract-1', null);
        $opened = $this->contract('contract-1', 'order-1', '1001');
        $this->keys->method('claim')->willReturn(true);
        $this->factory->expects(self::once())->method('create')->with($request)->willReturn($draft);
        $this->earlyOrderHandler->expects(self::once())->method('handle')->willReturnCallback(
            function (object $event) use ($draft): void {
                self::assertInstanceOf(ContractDraftCompletedEvent::class, $event);
                self::assertSame($draft, $event->getContract());
                self::assertSame('oxidpaypal', $event->getContext()->get('paymentId'));
                self::assertSame('merchant_charge', $event->getContext()->get('channel'));
                self::assertIsString($event->getContext()->get('sessionId'));
            }
        );
        $this->contracts->method('findById')->with('contract-1')->willReturn($opened);
        $this->keys->expects(self::once())->method('complete')->with($request, 'order-1');
        $this->keys->expects(self::never())->method('release');

        $result = $this->service->open($request);

        self::assertSame($opened, $result->contract);
        self::assertSame('order-1', $result->orderId);
        self::assertSame('1001', $result->orderNumber);
        self::assertFalse($result->replayed);
    }

    public function testOpen_NewKey_EntersAFreshScopeFirstAndTheContractsScopeAfter(): void
    {
        $this->keys->method('claim')->willReturn(true);
        $this->factory->method('create')->willReturn($this->contract('contract-1', null));
        $this->contracts->method('findById')->willReturn($this->contract('contract-1', 'order-1', '1001'));
        $scopes = [];
        $this->scope->method('enter')->willReturnCallback(
            function (string $scopeId, ?string $userId = null) use (&$scopes): void {
                $scopes[] = [$scopeId, $userId];
            }
        );

        $this->service->open($this->request());

        self::assertCount(2, $scopes);
        self::assertNotSame('contract-1', $scopes[0][0], 'the first scope has no contract yet');
        self::assertSame(['contract-1', 'user-1'], $scopes[1]);
        self::assertSame('user-1', $scopes[0][1]);
    }

    public function testOpen_TwoDifferentKeys_EnterTwoDifferentScopes(): void
    {
        $this->keys->method('claim')->willReturn(true);
        $this->factory->method('create')->willReturn($this->contract('contract-1', null));
        $this->contracts->method('findById')->willReturn($this->contract('contract-1', 'order-1', '1001'));
        $first = [];
        $this->scope->method('enter')->willReturnCallback(
            function (string $scopeId) use (&$first): void {
                $first[] = $scopeId;
            }
        );

        $this->service->open($this->request('key-1'));
        $this->service->open($this->request('key-2'));

        self::assertNotSame($first[0], $first[2], 'one scope for each attempt: nothing leaks from one to the next');
    }

    public function testOpen_SameKeyAgain_ReturnsTheSameOrderAndContractAndCreatesNothing(): void
    {
        $request = $this->request();
        $existing = $this->contract('contract-1', 'order-1', '1001');
        $this->keys->method('claim')->willReturn(false);
        $this->keys->method('orderIdOf')->willReturn('order-1');
        $this->contracts->method('findByOrderId')->with('order-1')->willReturn($existing);
        $this->factory->method('matches')->with($existing, $request)->willReturn(true);
        $this->factory->expects(self::never())->method('create');
        $this->earlyOrderHandler->expects(self::never())->method('handle');
        $this->keys->expects(self::never())->method('complete');

        $result = $this->service->open($request);

        self::assertSame($existing, $result->contract);
        self::assertSame('order-1', $result->orderId);
        self::assertSame('1001', $result->orderNumber);
        self::assertTrue($result->replayed);
    }

    public function testOpen_SameKeyOtherLine_IsRefused(): void
    {
        $existing = $this->contract('contract-1', 'order-1', '1001');
        $this->keys->method('claim')->willReturn(false);
        $this->keys->method('orderIdOf')->willReturn('order-1');
        $this->contracts->method('findByOrderId')->willReturn($existing);
        $this->factory->method('matches')->willReturn(false);

        $this->assertOpenRefused(FreeTextOrderException::IDEMPOTENCY_KEY_REUSED);
    }

    public function testOpen_KeyInFlight_IsRefusedAndTouchesNothing(): void
    {
        $this->keys->method('claim')->willReturn(false);
        $this->keys->method('orderIdOf')->willReturn(null);
        $this->factory->expects(self::never())->method('create');
        $this->keys->expects(self::never())->method('release');

        $this->assertOpenRefused(FreeTextOrderException::ATTEMPT_IN_FLIGHT);
    }

    public function testOpen_KeyNamesAnOrderWithNoContract_IsRefused(): void
    {
        $this->keys->method('claim')->willReturn(false);
        $this->keys->method('orderIdOf')->willReturn('order-1');
        $this->contracts->method('findByOrderId')->willReturn(null);

        $this->assertOpenRefused(FreeTextOrderException::ORDER_LOST);
    }

    public function testOpen_HandlerFails_EndsTheContractReleasesTheKeyAndRethrows(): void
    {
        $failure = new RuntimeException('order creation failed');
        $this->keys->method('claim')->willReturn(true);
        $this->factory->method('create')->willReturn($this->contract('contract-1', null));
        $this->earlyOrderHandler->method('handle')->willThrowException($failure);
        $reloaded = $this->contract('contract-1', 'order-1');
        $this->contracts->method('findById')->with('contract-1')->willReturn($reloaded);
        $this->terminations->expects(self::once())->method('fail')
            ->with($reloaded, 'free_text_order_not_opened')->willReturn(TerminationOutcome::Terminated);
        $this->keys->expects(self::once())->method('release');
        $this->keys->expects(self::never())->method('complete');

        try {
            $this->service->open($this->request());
            self::fail('the failure must reach the caller');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function testOpen_HandlerFailsAndEndingTheContractFailsToo_TheCauseStillReachesTheCaller(): void
    {
        $failure = new RuntimeException('order creation failed');
        $this->keys->method('claim')->willReturn(true);
        $this->factory->method('create')->willReturn($this->contract('contract-1', null));
        $this->earlyOrderHandler->method('handle')->willThrowException($failure);
        $this->contracts->method('findById')->willReturn($this->contract('contract-1', null));
        $this->terminations->method('fail')->willThrowException(new RuntimeException('database gone'));
        $this->keys->expects(self::once())->method('release');
        $this->logger->expects(self::once())->method('error');

        try {
            $this->service->open($this->request());
            self::fail('the failure must reach the caller');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function testOpen_ContractGoneAfterTheHandler_IsRefusedAndTheKeyReleased(): void
    {
        $this->keys->method('claim')->willReturn(true);
        $this->factory->method('create')->willReturn($this->contract('contract-1', null));
        $this->contracts->method('findById')->willReturn(null);
        $this->keys->expects(self::once())->method('release');

        $this->assertOpenRefused(FreeTextOrderException::ORDER_LOST);
    }

    public function testOpen_HandlerLeavesNoOrderOnTheContract_IsRefusedAndTheAttemptEnded(): void
    {
        $this->keys->method('claim')->willReturn(true);
        $this->factory->method('create')->willReturn($this->contract('contract-1', null));
        $this->contracts->method('findById')->willReturn($this->contract('contract-1', null));
        $this->terminations->expects(self::once())->method('fail');
        $this->keys->expects(self::once())->method('release');
        $this->keys->expects(self::never())->method('complete');

        $this->assertOpenRefused(FreeTextOrderException::ORDER_LOST);
    }

    private function assertOpenRefused(string $errorCode): void
    {
        try {
            $this->service->open($this->request());
        } catch (FreeTextOrderException $refused) {
            self::assertSame($errorCode, $refused->errorCode);

            return;
        }
        self::fail('expected a FreeTextOrderException with code ' . $errorCode);
    }

    private function contract(string $id, ?string $orderId, ?string $orderNumber = null): PaymentContractInterface
    {
        $contract = $this->createStub(PaymentContractInterface::class);
        $contract->method('getId')->willReturn($id);
        $contract->method('getOrderId')->willReturn($orderId);
        $contract->method('getUserId')->willReturn('user-1');
        $contract->method('getMetadata')->willReturnCallback(
            static fn (string $key): mixed => $key === 'order_number' ? $orderNumber : null
        );

        return $contract;
    }

    private function request(string $key = 'key-1'): FreeTextOrderRequest
    {
        return new FreeTextOrderRequest(
            'user-1',
            1,
            'oxidpaypal',
            new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900),
            $key,
            'merchant_charge'
        );
    }
}
