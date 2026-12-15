<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Repository;

use OxidEsales\PaymentBase\Contract\PaymentCustomer;

/**
 * Repository interface for payment customer records.
 *
 * @since 1.0.0
 */
interface PaymentCustomerRepositoryInterface
{
    /**
     * @throws PaymentCustomerAlreadyExistsException when the user already has a row for this provider and scope
     */
    public function save(PaymentCustomer $customer): void;

    /**
     * The user's mapping for one provider and one provider-supplied scope. The defaults ('', '') find the row written
     * before scoping, which keeps callers that do not know about scopes working unchanged.
     */
    public function findByUserId(string $userId, string $provider = '', string $scope = ''): ?PaymentCustomer;

    /**
     * The user's row written before scoping (provider '' and scope ''), for a provider to adopt after checking with its
     * own API that the customer id is valid in its scope.
     */
    public function findPreScoping(string $userId): ?PaymentCustomer;
}
