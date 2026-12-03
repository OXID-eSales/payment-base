<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use OxidEsales\PaymentBase\Adapter\ShopContextInterface;

/**
 * The checks of a free-text order that need the shop. The checks that need none (amount, text, VAT rate, the
 * request's own fields) are in the value objects and have run when a request exists. This class writes nothing.
 *
 * @since 1.9.0
 */
final class FreeTextOrderValidator implements FreeTextOrderValidatorInterface
{
    public function __construct(
        private readonly ShopContextInterface $shop,
        private readonly FreeTextOrderShopQueryInterface $shopQuery,
    ) {
    }

    /**
     * @throws FreeTextOrderException
     */
    public function validate(FreeTextOrderRequest $request): void
    {
        $this->refuseOtherShop($request);
        $this->refuseUnknown(
            $this->shopQuery->customerExists($request->userId),
            FreeTextOrderException::CUSTOMER_UNKNOWN,
            sprintf('The customer %s is not known in shop %d', $request->userId, $request->shopId)
        );
        $this->refuseUnknown(
            $this->shopQuery->paymentMethodExists($request->paymentId),
            FreeTextOrderException::PAYMENT_METHOD_UNKNOWN,
            sprintf('The payment method %s is not known in shop %d', $request->paymentId, $request->shopId)
        );
        $this->refuseUnknown(
            $this->shopQuery->currencyIsAllowed($request->line->currency),
            FreeTextOrderException::CURRENCY_NOT_ALLOWED,
            sprintf('Shop %d does not offer the currency %s', $request->shopId, $request->line->currency)
        );
    }

    private function refuseOtherShop(FreeTextOrderRequest $request): void
    {
        $activeShopId = $this->shop->getShopId();
        if ($request->shopId === $activeShopId) {
            return;
        }

        throw new FreeTextOrderException(
            FreeTextOrderException::SHOP_MISMATCH,
            sprintf('The request is for shop %d, the active shop is %d', $request->shopId, $activeShopId)
        );
    }

    private function refuseUnknown(bool $isKnown, string $errorCode, string $message): void
    {
        if ($isKnown) {
            return;
        }

        throw new FreeTextOrderException($errorCode, $message);
    }
}
