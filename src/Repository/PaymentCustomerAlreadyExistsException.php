<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Repository;

use RuntimeException;
use Throwable;

/**
 * Thrown by {@see PaymentCustomerRepositoryInterface::save()} when the user already has a row for this provider and
 * scope. Two checkouts of one user race to create the provider customer; the loser re-reads the winner's row instead
 * of keeping a second provider customer in the mapping.
 *
 * @since payment-customer-scope v1.0.0
 */
final class PaymentCustomerAlreadyExistsException extends RuntimeException
{
    public function __construct(
        public readonly string $userId,
        public readonly string $provider,
        public readonly string $scope,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('User %s already has a payment customer for provider "%s", scope "%s"', $userId, $provider, $scope),
            0,
            $previous,
        );
    }
}
