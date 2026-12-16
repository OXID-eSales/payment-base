<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Webhook;

use DateTimeImmutable;
use OxidEsales\PaymentBase\Logging\ThrowableSummary;
use OxidEsales\PaymentBase\Repository\WebhookLogRepositoryInterface;
use OxidEsales\PaymentBase\Webhook\AbstractWebhookProcessor;
use OxidEsales\PaymentBase\Webhook\Exception\WebhookSignatureException;
use OxidEsales\PaymentBase\Webhook\WebhookEvent;
use OxidEsales\PaymentBase\Webhook\WebhookLog;
use OxidEsales\PaymentBase\Webhook\WebhookRequest;
use OxidEsales\PaymentBase\Webhook\WebhookResult;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for AbstractWebhookProcessor Template Method pattern.
 *
 * Updated in Sprint 64g: Uses claimEvent() for atomic idempotency
 * instead of the TOCTOU-vulnerable existsByEventId() + save() pattern.
 */
#[CoversClass(\OxidEsales\PaymentBase\Webhook\AbstractWebhookProcessor::class)]
class AbstractWebhookProcessorTest extends TestCase
{
    private WebhookLogRepositoryInterface&MockObject $logRepository;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->logRepository = $this->createMock(WebhookLogRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testProcessSuccessfulWebhook(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_123","type":"payment_intent.succeeded"}',
            signature: 'valid_signature',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $event = new WebhookEvent(
            id: 'evt_123',
            type: 'payment_intent.succeeded',
            data: ['object' => ['id' => 'pi_123']],
            created: time()
        );

        $this->logRepository->expects($this->once())
            ->method('claimEvent')
            ->with('evt_123', 'test_provider', 'payment_intent.succeeded')
            ->willReturn(true);

        $this->logRepository->expects($this->once())
            ->method('updateStatus')
            ->with('evt_123', 'processed', $this->anything());

        $processor = $this->createTestProcessor($event, WebhookResult::success('fulfilled'));

        // Act
        $result = $processor->process($request);

        // Assert
        $this->assertTrue($result->isSuccess());
        $this->assertSame('fulfilled', $result->action);
    }

    public function testProcessSkipsAlreadyProcessedWebhook(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_123","type":"payment_intent.succeeded"}',
            signature: 'valid_signature',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $event = new WebhookEvent(
            id: 'evt_123',
            type: 'payment_intent.succeeded',
            data: ['object' => ['id' => 'pi_123']],
            created: time()
        );

        $this->logRepository->expects($this->once())
            ->method('claimEvent')
            ->with('evt_123', 'test_provider', 'payment_intent.succeeded')
            ->willReturn(false); // Already claimed

        $this->logger->expects($this->once())
            ->method('info')
            ->with(
                $this->stringContains('already processed'),
                $this->arrayHasKey('eventId')
            );

        $processor = $this->createTestProcessor($event, WebhookResult::success('fulfilled'));

        // Act
        $result = $processor->process($request);

        // Assert
        $this->assertTrue($result->isSuccess());
        $this->assertSame('skipped', $result->action);
        $this->assertStringContainsString('Already processed', $result->error ?? '');
    }

    public function testProcessReturnsFailureOnInvalidSignature(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_123"}',
            signature: 'invalid_signature',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $this->logRepository->expects($this->never())
            ->method('claimEvent');

        $processor = $this->createTestProcessorWithSignatureFailure('Invalid webhook signature');

        // Act
        $result = $processor->process($request);

        // Assert
        $this->assertTrue($result->isFailure());
        $this->assertSame('signature_invalid', $result->action);
        $this->assertSame('Webhook signature verification failed', $result->error);
    }

    public function testAnEventRefusedBeforeTheClaimIsAnsweredWithoutClaimingOrProcessingIt(): void
    {
        $event = new WebhookEvent('evt_other_shop', 'payment_intent.succeeded', ['object' => ['id' => 'pi_1']], time());
        $refusal = WebhookResult::success('ignored_foreign_shop');

        $this->logRepository->expects($this->never())->method('claimEvent');
        $this->logRepository->expects($this->never())->method('updateStatus');

        $processor = $this->createTestProcessorRefusingBeforeClaim($event, $refusal);

        self::assertSame($refusal, $processor->process($this->request()));
        self::assertFalse($processor->processed);
    }

    public function testAnEventNotRefusedBeforeTheClaimIsClaimedAndProcessed(): void
    {
        $event = new WebhookEvent('evt_own_shop', 'payment_intent.succeeded', ['object' => ['id' => 'pi_1']], time());

        $this->logRepository->expects($this->once())->method('claimEvent')
            ->with('evt_own_shop', 'test_provider', 'payment_intent.succeeded')->willReturn(true);

        $processor = $this->createTestProcessorRefusingBeforeClaim($event, null);

        self::assertSame('fulfilled', $processor->process($this->request())->action);
        self::assertTrue($processor->processed);
    }

    public function testProcessClaimsEventAtomically(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_456","type":"charge.refunded"}',
            signature: 'valid_signature',
            remoteIp: '192.168.1.1',
            receivedAt: new DateTimeImmutable('2026-01-21 10:00:00')
        );

        $event = new WebhookEvent(
            id: 'evt_456',
            type: 'charge.refunded',
            data: ['object' => ['id' => 'ch_123', 'amount_refunded' => 1000]],
            created: time()
        );

        $this->logRepository->expects($this->once())
            ->method('claimEvent')
            ->with('evt_456', 'test_provider', 'charge.refunded')
            ->willReturn(true);

        $processor = $this->createTestProcessor($event, WebhookResult::success('refunded'));

        // Act
        $processor->process($request);
    }

    public function testProcessUpdatesStatusOnSuccess(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_789"}',
            signature: 'valid',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $event = new WebhookEvent(
            id: 'evt_789',
            type: 'payment_intent.succeeded',
            data: [],
            created: time()
        );

        $this->logRepository->expects($this->once())
            ->method('claimEvent')
            ->willReturn(true);

        $this->logRepository->expects($this->once())
            ->method('updateStatus')
            ->with('evt_789', 'processed', $this->anything());

        $processor = $this->createTestProcessor($event, WebhookResult::success('fulfilled'));

        // Act
        $result = $processor->process($request);

        // Assert
        $this->assertTrue($result->isSuccess());
    }

    public function testProcessUpdatesStatusOnFailure(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_fail"}',
            signature: 'valid',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $event = new WebhookEvent(
            id: 'evt_fail',
            type: 'payment_intent.failed',
            data: [],
            created: time()
        );

        $this->logRepository->expects($this->once())
            ->method('claimEvent')
            ->willReturn(true);

        $this->logRepository->expects($this->once())
            ->method('updateStatus')
            ->with('evt_fail', 'failed', $this->anything());

        $processor = $this->createTestProcessor($event, WebhookResult::failure('contract_failed', 'Payment declined'));

        // Act
        $result = $processor->process($request);

        // Assert
        $this->assertTrue($result->isFailure());
    }

    public function testProcessHandlesExceptionInProcessEvent(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_exception"}',
            signature: 'valid',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $event = new WebhookEvent(
            id: 'evt_exception',
            type: 'payment_intent.succeeded',
            data: [],
            created: time()
        );

        $this->logRepository->expects($this->once())
            ->method('claimEvent')
            ->willReturn(true);

        $this->logRepository->expects($this->once())
            ->method('updateStatus')
            ->with('evt_exception', 'failed', $this->anything());

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('processing failed'),
                $this->arrayHasKey('throwable')
            );

        $processor = $this->createTestProcessorWithProcessingException(
            $event,
            new \RuntimeException('Database connection failed')
        );

        // Act
        $result = $processor->process($request);

        // Assert
        $this->assertTrue($result->isFailure());
        $this->assertSame('processing_failed', $result->action);
        $this->assertSame('Webhook processing failed', $result->error);
    }

    /**
     * VR-18 L1 — a handler exception's message may embed SQL parameters or an SDK request body:
     * it reaches neither the log, the webhook log row nor the PSP's response.
     */
    public function testAHandlerFailureLeaksNoMessageToTheLogTheRowOrTheResponse(): void
    {
        $request = new WebhookRequest(
            payload: '{"id":"evt_pii"}',
            signature: 'valid',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );
        $event = new WebhookEvent(id: 'evt_pii', type: 'payment_intent.succeeded', data: [], created: time());
        $leaky = new \RuntimeException('with params ["zoe@example.test", "Hauptstr. 1", "tkn_abc"]', 5);

        $this->logRepository->method('claimEvent')->willReturn(true);
        $storedError = null;
        $this->logRepository->method('updateStatus')->willReturnCallback(
            static function (string $eventId, string $status, ?string $error) use (&$storedError): void {
                $storedError = $error;
            }
        );
        $loggedContext = [];
        $this->logger->method('error')->willReturnCallback(
            static function (string $message, array $context) use (&$loggedContext): void {
                $loggedContext = $context;
            }
        );

        $result = $this->createTestProcessorWithProcessingException($event, $leaky)->process($request);

        $everythingKept = json_encode([$result->toArray(), $storedError, $loggedContext], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('zoe@example.test', $everythingKept);
        $this->assertStringNotContainsString('tkn_', $everythingKept);
        $this->assertSame(\RuntimeException::class, $loggedContext['throwable']['class']);
        $this->assertSame(5, $loggedContext['throwable']['code']);
        $this->assertSame(\RuntimeException::class . ' (code 5)', $storedError);
    }

    /**
     * VR-19 W1 — a TypeError (a stale DI container on pay1, 2026-10-30) left the
     * row `claimed`: every retry was then answered "Already processed" and the
     * payment never committed. Any Throwable ends the delivery as `failed`.
     */
    public function testAnErrorInProcessEventMarksTheDeliveryFailedSoTheRetryCanReclaimIt(): void
    {
        $request = new WebhookRequest(
            payload: '{"id":"evt_error"}',
            signature: 'valid',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );
        $event = new WebhookEvent(id: 'evt_error', type: 'payment_intent.succeeded', data: [], created: time());

        $this->logRepository->expects($this->once())->method('claimEvent')->willReturn(true);
        $this->logRepository->expects($this->once())
            ->method('updateStatus')
            ->with('evt_error', 'failed', $this->anything());

        $processor = $this->createTestProcessorWithProcessingException(
            $event,
            new \TypeError('Argument #3 ($paidSessions) must be of type PaidSessionSettler, Monolog\\Logger given')
        );

        $result = $processor->process($request);

        $this->assertTrue($result->isFailure());
        $this->assertSame('processing_failed', $result->action);
    }

    public function testProcessPassesContractIdToUpdateStatus(): void
    {
        // Arrange
        $request = new WebhookRequest(
            payload: '{"id":"evt_contract"}',
            signature: 'valid',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $event = new WebhookEvent(
            id: 'evt_contract',
            type: 'payment_intent.succeeded',
            data: [],
            created: time()
        );

        $this->logRepository->expects($this->once())
            ->method('claimEvent')
            ->willReturn(true);

        // updateStatus(eventId, status, error, contractId)
        $this->logRepository->expects($this->once())
            ->method('updateStatus')
            ->with('evt_contract', 'processed', null, 'contract_abc123');

        $resultWithContractId = WebhookResult::success('fulfilled');

        $processor = $this->createTestProcessorWithContractId($event, $resultWithContractId, 'contract_abc123');

        // Act
        $processor->process($request);
    }

    private function request(): WebhookRequest
    {
        return new WebhookRequest(
            payload: '{"id":"evt_1"}',
            signature: 'valid_signature',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );
    }

    /**
     * A processor whose pre-claim refusal is the given result (null: not refused); records whether processEvent ran.
     */
    private function createTestProcessorRefusingBeforeClaim(WebhookEvent $event, ?WebhookResult $refusal): AbstractWebhookProcessor
    {
        return new class (
            $this->logRepository,
            $this->logger,
            $event,
            $refusal
        ) extends AbstractWebhookProcessor {
            public bool $processed = false;

            public function __construct(
                WebhookLogRepositoryInterface $logRepository,
                LoggerInterface $logger,
                private readonly WebhookEvent $testEvent,
                private readonly ?WebhookResult $refusal
            ) {
                parent::__construct($logRepository, $logger, new ThrowableSummary([]));
            }

            protected function getProviderName(): string
            {
                return 'test_provider';
            }

            protected function parseAndValidateRequest(WebhookRequest $request): WebhookEvent
            {
                return $this->testEvent;
            }

            protected function refusalBeforeClaim(WebhookEvent $event): ?WebhookResult
            {
                return $this->refusal;
            }

            protected function processEvent(WebhookEvent $event): WebhookResult
            {
                $this->processed = true;

                return WebhookResult::success('fulfilled');
            }

            protected function getContractIdFromResult(WebhookResult $result): ?string
            {
                return null;
            }
        };
    }

    /**
     * Create a test processor with controlled behavior.
     */
    private function createTestProcessor(WebhookEvent $event, WebhookResult $result): AbstractWebhookProcessor
    {
        return new class (
            $this->logRepository,
            $this->logger,
            $event,
            $result
        ) extends AbstractWebhookProcessor {
            public function __construct(
                WebhookLogRepositoryInterface $logRepository,
                LoggerInterface $logger,
                private readonly WebhookEvent $testEvent,
                private readonly WebhookResult $testResult
            ) {
                parent::__construct($logRepository, $logger, new ThrowableSummary([]));
            }

            protected function getProviderName(): string
            {
                return 'test_provider';
            }

            protected function parseAndValidateRequest(WebhookRequest $request): WebhookEvent
            {
                return $this->testEvent;
            }

            protected function processEvent(WebhookEvent $event): WebhookResult
            {
                return $this->testResult;
            }

            protected function getContractIdFromResult(WebhookResult $result): ?string
            {
                return null;
            }
        };
    }

    /**
     * Create a test processor that throws WebhookSignatureException.
     */
    private function createTestProcessorWithSignatureFailure(string $message): AbstractWebhookProcessor
    {
        return new class (
            $this->logRepository,
            $this->logger,
            $message
        ) extends AbstractWebhookProcessor {
            public function __construct(
                WebhookLogRepositoryInterface $logRepository,
                LoggerInterface $logger,
                private readonly string $errorMessage
            ) {
                parent::__construct($logRepository, $logger, new ThrowableSummary([]));
            }

            protected function getProviderName(): string
            {
                return 'test_provider';
            }

            protected function parseAndValidateRequest(WebhookRequest $request): WebhookEvent
            {
                throw new WebhookSignatureException($this->errorMessage);
            }

            protected function processEvent(WebhookEvent $event): WebhookResult
            {
                return WebhookResult::success('should_not_reach');
            }

            protected function getContractIdFromResult(WebhookResult $result): ?string
            {
                return null;
            }
        };
    }

    /**
     * Create a test processor that throws exception in processEvent.
     */
    private function createTestProcessorWithProcessingException(
        WebhookEvent $event,
        \Throwable $exception
    ): AbstractWebhookProcessor {
        return new class (
            $this->logRepository,
            $this->logger,
            $event,
            $exception
        ) extends AbstractWebhookProcessor {
            public function __construct(
                WebhookLogRepositoryInterface $logRepository,
                LoggerInterface $logger,
                private readonly WebhookEvent $testEvent,
                private readonly \Throwable $testException
            ) {
                parent::__construct($logRepository, $logger, new ThrowableSummary([]));
            }

            protected function getProviderName(): string
            {
                return 'test_provider';
            }

            protected function parseAndValidateRequest(WebhookRequest $request): WebhookEvent
            {
                return $this->testEvent;
            }

            protected function processEvent(WebhookEvent $event): WebhookResult
            {
                throw $this->testException;
            }

            protected function getContractIdFromResult(WebhookResult $result): ?string
            {
                return null;
            }
        };
    }

    /**
     * Create a test processor that returns a contract ID.
     */
    private function createTestProcessorWithContractId(
        WebhookEvent $event,
        WebhookResult $result,
        string $contractId
    ): AbstractWebhookProcessor {
        return new class (
            $this->logRepository,
            $this->logger,
            $event,
            $result,
            $contractId
        ) extends AbstractWebhookProcessor {
            public function __construct(
                WebhookLogRepositoryInterface $logRepository,
                LoggerInterface $logger,
                private readonly WebhookEvent $testEvent,
                private readonly WebhookResult $testResult,
                private readonly string $testContractId
            ) {
                parent::__construct($logRepository, $logger, new ThrowableSummary([]));
            }

            protected function getProviderName(): string
            {
                return 'test_provider';
            }

            protected function parseAndValidateRequest(WebhookRequest $request): WebhookEvent
            {
                return $this->testEvent;
            }

            protected function processEvent(WebhookEvent $event): WebhookResult
            {
                return $this->testResult;
            }

            protected function getContractIdFromResult(WebhookResult $result): ?string
            {
                return $this->testContractId;
            }
        };
    }
}
