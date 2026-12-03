<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

/**
 * Everything a provider module says to make an order from one free-text line. Nothing has a default: a missing value
 * is the caller's defect and is refused by name.
 *
 * `$idempotencyKey` is the caller's: the same key for the same customer gives the same order. A renewal uses one key
 * for each period; a back-office charge uses one for each form it showed. `$channel` says who opened the order
 * (`merchant_charge`, `subscription_renewal`, ...) and travels as `channel` in the contract metadata, like the
 * channel of a headless checkout.
 *
 * @since 1.9.0
 */
final readonly class FreeTextOrderRequest
{
    /** The width of the idempotency key column (`oe_payments_idempotency.OXKEY`), which holds a hash of it. */
    public const MAX_KEY_LENGTH = 128;

    public function __construct(
        public string $userId,
        public int $shopId,
        public string $paymentId,
        public FreeTextOrderLine $line,
        public string $idempotencyKey,
        public string $channel,
    ) {
        $this->refuseEmpty('userId', $userId === '');
        $this->refuseEmpty('shopId', $shopId < 1);
        $this->refuseEmpty('paymentId', $paymentId === '');
        $this->refuseEmpty('idempotencyKey', $idempotencyKey === '');
        $this->refuseEmpty('channel', $channel === '');
        $this->refuseKeyThatIsTooLong();
    }

    private function refuseEmpty(string $field, bool $isEmpty): void
    {
        if (!$isEmpty) {
            return;
        }

        throw new FreeTextOrderException(
            FreeTextOrderException::REQUEST_INCOMPLETE,
            sprintf('The request has no %s', $field)
        );
    }

    private function refuseKeyThatIsTooLong(): void
    {
        if (strlen($this->idempotencyKey) <= self::MAX_KEY_LENGTH) {
            return;
        }

        throw new FreeTextOrderException(
            FreeTextOrderException::IDEMPOTENCY_KEY_TOO_LONG,
            sprintf('The idempotency key is longer than %d characters', self::MAX_KEY_LENGTH)
        );
    }
}
