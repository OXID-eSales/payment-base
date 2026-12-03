<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

/**
 * The checks of a free-text order that need the shop. Writes nothing.
 *
 * @since 1.9.0
 */
interface FreeTextOrderValidatorInterface
{
    /**
     * @throws FreeTextOrderException with the code of the first check that fails
     */
    public function validate(FreeTextOrderRequest $request): void;
}
