<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Adapter;

use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;

/**
 * An order that can write itself from one free-text line (payment-base's Order extension). The parts that need
 * core's protected order methods live there; the writer decides when.
 *
 * @since 1.9.0
 */
interface FreeTextWritableOrderInterface
{
    /**
     * Writes the order row and its one order line, draws the order number and writes the payment row. The order is
     * `NOT_FINISHED`, has no delivery or payment cost, no voucher, and touches no stock and no catalog article.
     *
     * @throws \RuntimeException when core refuses a write
     */
    public function writeFreeTextLine(User $user, FreeTextOrderLine $line, string $paymentId): void;
}
