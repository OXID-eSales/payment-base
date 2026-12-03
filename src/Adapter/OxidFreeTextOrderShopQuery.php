<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Adapter;

use OxidEsales\Eshop\Application\Model\Payment;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderShopQueryInterface;

/**
 * The shop's answers for a free-text order, for the active shop.
 *
 * A customer is known when the row loads and belongs to the active shop - or to every shop, when the shop shares its
 * customers over the mall (`blMallUsers`), as core's own login does. A payment method is known when it exists; it need
 * not be active for the storefront (a merchant can charge a saved account while the method is off at the checkout).
 * A currency is allowed when the shop's currency list names it.
 *
 * @since 1.9.0
 */
final class OxidFreeTextOrderShopQuery implements FreeTextOrderShopQueryInterface
{
    public function customerExists(string $userId): bool
    {
        /** @var User $user */
        $user = oxNew(User::class);
        if (!$user->load($userId)) {
            return false;
        }

        $config = Registry::getConfig();

        return (bool) $config->getConfigParam('blMallUsers')
            || (int) $user->getFieldData('oxshopid') === (int) $config->getShopId();
    }

    public function paymentMethodExists(string $paymentId): bool
    {
        /** @var Payment $payment */
        $payment = oxNew(Payment::class);

        return $payment->load($paymentId);
    }

    public function currencyIsAllowed(string $currency): bool
    {
        return is_object(Registry::getConfig()->getCurrencyObject($currency));
    }
}
