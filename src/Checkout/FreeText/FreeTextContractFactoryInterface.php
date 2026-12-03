<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use OxidEsales\PaymentBase\Contract\PaymentContractInterface;

/**
 * The contract of a free-text line: made from the request, and read back from the contract by whoever needs the line
 * (the order writer, the replay check).
 *
 * @since 1.9.0
 */
interface FreeTextContractFactoryInterface
{
    /**
     * A saved DRAFT contract of the customer and the active shop, with the one line in its snapshot.
     */
    public function create(FreeTextOrderRequest $request): PaymentContractInterface;

    /**
     * The line a free-text contract carries, or null for a contract that is not one.
     */
    public function lineOf(PaymentContractInterface $contract): ?FreeTextOrderLine;

    /**
     * Whether the contract was made for exactly this request (customer, payment method, line).
     */
    public function matches(PaymentContractInterface $contract, FreeTextOrderRequest $request): bool;
}
