<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

/**
 * The idempotency record of a free-text order request: who owns the key now, and which order it names.
 *
 * @since 1.9.0
 */
interface FreeTextOrderKeysInterface
{
    /**
     * Takes the key for this request when nobody holds it. One statement: two concurrent claims cannot both win.
     */
    public function claim(FreeTextOrderRequest $request): bool;

    /**
     * The order the key names, or null when the key has no order yet (a request holds it in flight) or is unknown.
     */
    public function orderIdOf(FreeTextOrderRequest $request): ?string;

    public function complete(FreeTextOrderRequest $request, string $orderId): void;

    /**
     * Frees the key so the caller's next try goes through (the request failed and left no order).
     */
    public function release(FreeTextOrderRequest $request): void;
}
