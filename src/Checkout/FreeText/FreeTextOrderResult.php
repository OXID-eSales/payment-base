<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use OxidEsales\PaymentBase\Contract\PaymentContractInterface;

/**
 * The order and the contract of a free-text line. `$replayed` is true when the idempotency key had an order already
 * and nothing was created now.
 *
 * @since 1.9.0
 */
final readonly class FreeTextOrderResult
{
    public function __construct(
        public PaymentContractInterface $contract,
        public string $orderId,
        public string $orderNumber,
        public bool $replayed,
    ) {
    }
}
