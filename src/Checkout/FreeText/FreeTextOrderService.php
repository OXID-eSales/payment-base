<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use OxidEsales\PaymentBase\Checkout\Context\HeadlessCheckoutScopeInterface;
use OxidEsales\PaymentBase\Contract\ContractTerminationServiceInterface;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\EventSystem\Event\Contract\ContractDraftCompletedEvent;
use OxidEsales\PaymentBase\EventSystem\Event\EventContext;
use OxidEsales\PaymentBase\EventSystem\Handler\HandlerInterface;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Validate, claim the key, make the contract, let the early-order handler make the order, answer.
 *
 * The handler is the existing EarlyOrderCreationHandler (claim, `draft → not_finished → pending`, OrderCreatedEvent),
 * wired with the free-text order writer and called here directly. It is not dispatched: the Stripe module registers
 * the same class on the dispatcher, and a dispatched ContractDraftCompletedEvent would create the order twice.
 *
 * A fresh headless scope for each attempt keeps the "open attempt" the handler remembers away from the caller's
 * session: no second charge for the same customer continues the first one's contract.
 *
 * @since 1.9.0
 */
final class FreeTextOrderService implements FreeTextOrderServiceInterface
{
    private const REASON_NOT_OPENED = 'free_text_order_not_opened';

    private const METADATA_ORDER_NUMBER = 'order_number';

    public function __construct(
        private readonly FreeTextOrderValidatorInterface $validator,
        private readonly FreeTextOrderKeysInterface $keys,
        private readonly FreeTextContractFactoryInterface $contractFactory,
        private readonly HandlerInterface $earlyOrderHandler,
        private readonly ContractRepositoryInterface $contracts,
        private readonly ContractTerminationServiceInterface $terminations,
        private readonly HeadlessCheckoutScopeInterface $scope,
        private readonly LoggerInterface $logger,
        private readonly ThrowableSummaryInterface $throwableSummary,
    ) {
    }

    public function open(FreeTextOrderRequest $request): FreeTextOrderResult
    {
        $this->validator->validate($request);
        if (!$this->keys->claim($request)) {
            return $this->replay($request);
        }

        try {
            $result = $this->openNew($request);
        } catch (Throwable $failure) {
            $this->keys->release($request);
            throw $failure;
        }
        $this->keys->complete($request, $result->orderId);

        return $result;
    }

    private function replay(FreeTextOrderRequest $request): FreeTextOrderResult
    {
        $orderId = $this->keys->orderIdOf($request);
        if ($orderId === null) {
            throw new FreeTextOrderException(
                FreeTextOrderException::ATTEMPT_IN_FLIGHT,
                'Another request holds this idempotency key and has no order yet'
            );
        }
        $contract = $this->contracts->findByOrderId($orderId);
        if ($contract === null) {
            throw $this->orderLost(sprintf('The idempotency key names order %s, which has no contract', $orderId));
        }
        if (!$this->contractFactory->matches($contract, $request)) {
            throw new FreeTextOrderException(
                FreeTextOrderException::IDEMPOTENCY_KEY_REUSED,
                sprintf('The idempotency key belongs to order %s, which was made for other data', $orderId)
            );
        }

        return new FreeTextOrderResult($contract, $orderId, $this->orderNumberOf($contract), true);
    }

    private function openNew(FreeTextOrderRequest $request): FreeTextOrderResult
    {
        $this->scope->enter($this->scopeIdOf($request), $request->userId);
        $draft = $this->contractFactory->create($request);
        $contractId = (string) $draft->getId();

        try {
            $this->earlyOrderHandler->handle(new ContractDraftCompletedEvent($draft, new EventContext([
                'paymentId' => $request->paymentId,
                'sessionId' => 'free-text:' . $contractId,
                'channel' => $request->channel,
                'freeText' => true,
            ])));
            $opened = $this->openedContract($contractId);
            $orderNumber = $this->orderNumberOf($opened);
        } catch (Throwable $failure) {
            $this->endAttempt($contractId);
            throw $failure;
        }
        $this->scope->enter($contractId, $request->userId);

        return new FreeTextOrderResult($opened, (string) $opened->getOrderId(), $orderNumber, false);
    }

    /**
     * The contract after the handler: reloaded, because the handler saved a newer copy, and with its order.
     */
    private function openedContract(string $contractId): PaymentContractInterface
    {
        $opened = $this->contracts->findById($contractId);
        if ($opened === null || $opened->getOrderId() === null || $opened->getOrderId() === '') {
            throw $this->orderLost(sprintf('Contract %s has no order after the early-order step', $contractId));
        }

        return $opened;
    }

    private function orderNumberOf(PaymentContractInterface $contract): string
    {
        $orderNumber = $contract->getMetadata(self::METADATA_ORDER_NUMBER);
        if (!is_string($orderNumber) || $orderNumber === '') {
            throw $this->orderLost(sprintf('Contract %s carries no order number', (string) $contract->getId()));
        }

        return $orderNumber;
    }

    /**
     * An attempt that did not reach an order ends the shared way: the contract fails and its order, if the step got
     * that far, is stornoed. The cause is what the caller needs, so a failure here is logged and not thrown.
     */
    private function endAttempt(string $contractId): void
    {
        try {
            $contract = $this->contracts->findById($contractId);
            if ($contract !== null) {
                $this->terminations->fail($contract, self::REASON_NOT_OPENED);
            }
        } catch (Throwable $cleanupFailure) {
            $this->logger->error('[FreeTextOrder] the attempt could not be ended', [
                'contractId' => $contractId,
                'throwable' => $this->throwableSummary->fromThrowable($cleanupFailure),
            ]);
        }
    }

    private function scopeIdOf(FreeTextOrderRequest $request): string
    {
        return 'free-text-' . md5($request->userId . "\0" . $request->idempotencyKey);
    }

    private function orderLost(string $message): FreeTextOrderException
    {
        return new FreeTextOrderException(FreeTextOrderException::ORDER_LOST, $message);
    }
}
