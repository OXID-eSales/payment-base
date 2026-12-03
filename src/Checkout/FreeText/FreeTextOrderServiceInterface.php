<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

/**
 * The one entry point of a provider module that charges outside the checkout: an order with its payment contract,
 * made from one free-text line for a known customer.
 *
 * The contract it answers is `pending` and has its order (`NOT_FINISHED`), like the contract of a checkout at the
 * moment the customer leaves for the provider. The caller does the provider's work next (`setProvider`, the create
 * call, the settle) with the code it has for a checkout contract. When the payment fails, the caller ends the attempt
 * with {@see \OxidEsales\PaymentBase\Contract\ContractTerminationServiceInterface::cancel()}, before any commit.
 *
 * @since 1.9.0
 */
interface FreeTextOrderServiceInterface
{
    /**
     * @throws FreeTextOrderException the request is invalid, or the key is in use for other data or in flight; no
     *         order and no contract was written (an `ATTEMPT_IN_FLIGHT` refusal leaves the other request's work)
     */
    public function open(FreeTextOrderRequest $request): FreeTextOrderResult;
}
