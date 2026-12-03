<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use RuntimeException;

/**
 * Why an order from a free-text line was refused. `$errorCode` is stable and machine-readable; the message is for the
 * developer and names ids and field names, never the item text or a customer's data (it reaches logs).
 *
 * Every code except {@see self::ATTEMPT_IN_FLIGHT} and {@see self::ORDER_LOST} means "nothing was written".
 *
 * @since 1.9.0
 */
final class FreeTextOrderException extends RuntimeException
{
    public const AMOUNT_NOT_POSITIVE = 'amount_not_positive';

    public const AMOUNT_TOO_LARGE = 'amount_too_large';

    public const ITEM_TEXT_EMPTY = 'item_text_empty';

    public const ITEM_TEXT_TOO_LONG = 'item_text_too_long';

    public const ITEM_TEXT_INVALID = 'item_text_invalid';

    public const VAT_RATE_OUT_OF_RANGE = 'vat_rate_out_of_range';

    public const CURRENCY_INVALID = 'currency_invalid';

    /** A required field of the request is empty. The message names the field. */
    public const REQUEST_INCOMPLETE = 'request_incomplete';

    public const IDEMPOTENCY_KEY_TOO_LONG = 'idempotency_key_too_long';

    public const CUSTOMER_UNKNOWN = 'customer_unknown';

    public const PAYMENT_METHOD_UNKNOWN = 'payment_method_unknown';

    /** The currency is a valid code, but the active shop does not offer it. */
    public const CURRENCY_NOT_ALLOWED = 'currency_not_allowed';

    public const SHOP_MISMATCH = 'shop_mismatch';

    /** The same key came again with other data. */
    public const IDEMPOTENCY_KEY_REUSED = 'idempotency_key_reused';

    /** Another request holds the key and has no order yet. The caller tries again later. */
    public const ATTEMPT_IN_FLIGHT = 'attempt_in_flight';

    /** The key names an order that has no contract. A defect of the data, not of the caller. */
    public const ORDER_LOST = 'order_lost';

    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
