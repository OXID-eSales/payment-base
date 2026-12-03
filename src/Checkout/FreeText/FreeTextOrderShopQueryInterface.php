<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

/**
 * What the validation of a free-text order asks the shop. Each answer is about the active shop (in a mall, the shop
 * of the request): a customer, a payment method or a currency another shop knows is unknown here.
 *
 * @since 1.9.0
 */
interface FreeTextOrderShopQueryInterface
{
    public function customerExists(string $userId): bool;

    public function paymentMethodExists(string $paymentId): bool;

    public function currencyIsAllowed(string $currency): bool;
}
