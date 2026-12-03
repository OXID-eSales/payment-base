<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Adapter;

use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\PaymentBase\Adapter\Exception\ShopOrderException;
use OxidEsales\PaymentBase\Adapter\Request\CreateOrderRequest;
use OxidEsales\PaymentBase\Adapter\Response\OrderResponse;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextContractFactoryInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use Throwable;

/**
 * The early order of a contract that carries a free-text line. It is the free-text twin of
 * {@see OxidShopOrderService}: EarlyOrderCreationHandler asks an {@see EarlyOrderWriterInterface} for the order and
 * does not care where the lines come from. The line is read from the contract; the core order is written by
 * payment-base's Order extension, which can reach the protected methods of core's Order.
 *
 * Only a new contract is written. A free-text order is never written again (one line, one amount: a new amount is a
 * new request with a new key).
 *
 * @since 1.9.0
 */
class OxidFreeTextEarlyOrderWriter implements EarlyOrderWriterInterface
{
    private const STATUS_NOT_FINISHED = 'NOT_FINISHED';

    public function __construct(
        private readonly FreeTextContractFactoryInterface $contracts,
        private readonly OrderShippingAddressCopier $shippingAddressCopier,
        private readonly ThrowableSummaryInterface $throwableSummary,
    ) {
    }

    public function write(PaymentContractInterface $contract, CreateOrderRequest $request): OrderResponse
    {
        $line = $this->lineOf($contract);
        $this->refuseContractThatHasAnOrder($contract);
        $user = $this->userOf($contract);
        $order = $this->writableOrder($contract);

        try {
            $order->writeFreeTextLine($user, $line, $request->paymentId);
            $this->shippingAddressCopier->copyBillingWhenShippingEmpty($order);
            $order->save();
        } catch (Throwable $failure) {
            throw $this->wrap($failure, $contract);
        }

        return new OrderResponse(
            orderId: (string) $order->getId(),
            orderNumber: (int) $order->getFieldData('oxordernr'),
            userId: (string) $user->getId(),
            totalAmount: $line->grossAmount(),
            currency: $line->currency,
            status: self::STATUS_NOT_FINISHED,
            paymentId: $request->paymentId,
            metadata: $request->metadata,
        );
    }

    private function lineOf(PaymentContractInterface $contract): FreeTextOrderLine
    {
        $line = $this->contracts->lineOf($contract);
        if ($line === null) {
            throw new ShopOrderException(
                message: 'The contract carries no free-text line',
                errorCode: 'free_text_line_missing',
                context: ['contract_id' => $contract->getId()],
            );
        }

        return $line;
    }

    private function refuseContractThatHasAnOrder(PaymentContractInterface $contract): void
    {
        if ($contract->getOrderId() === null) {
            return;
        }

        throw new ShopOrderException(
            message: 'A free-text order is written once and not written again',
            errorCode: 'free_text_order_not_rewritable',
            context: ['contract_id' => $contract->getId(), 'order_id' => $contract->getOrderId()],
        );
    }

    private function userOf(PaymentContractInterface $contract): User
    {
        $user = $this->loadUser($contract->getUserId());
        if ($user === null) {
            throw new ShopOrderException(
                message: 'User not found',
                errorCode: 'user_not_found',
                context: ['user_id' => $contract->getUserId(), 'contract_id' => $contract->getId()],
            );
        }

        return $user;
    }

    /**
     * @return Order&FreeTextWritableOrderInterface
     */
    private function writableOrder(PaymentContractInterface $contract): Order
    {
        $order = $this->newOrder();
        if (!$order instanceof FreeTextWritableOrderInterface) {
            // The Order extension is missing from the class chain (module not activated or chain not regenerated).
            throw new ShopOrderException(
                message: 'The shop order class cannot write a free-text line: the Order extension is not active',
                errorCode: 'free_text_order_unsupported',
                context: ['contract_id' => $contract->getId()],
            );
        }

        return $order;
    }

    /**
     * Ids and the cause's class only: core's message may carry bound SQL parameters, the customer's data.
     */
    private function wrap(Throwable $failure, PaymentContractInterface $contract): ShopOrderException
    {
        return new ShopOrderException(
            message: 'Unexpected error during free-text order creation',
            errorCode: 'unexpected_error',
            context: [
                'exception_class' => $failure::class,
                'throwable' => $this->throwableSummary->fromThrowable($failure),
                'contract_id' => $contract->getId(),
            ],
            previous: $failure,
        );
    }

    /**
     * Seam: the one oxNew() for the order core writes.
     */
    protected function newOrder(): Order
    {
        /** @var Order $order */
        $order = oxNew(Order::class);

        return $order;
    }

    /**
     * Seam: the customer of the contract, loaded in full (the order copies the address fields).
     */
    protected function loadUser(string $userId): ?User
    {
        /** @var User $user */
        $user = oxNew(User::class);

        return $user->load($userId) ? $user : null;
    }
}
