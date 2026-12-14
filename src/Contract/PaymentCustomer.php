<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Contract;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use OxidEsales\PaymentBase\Model\AbstractModel;
use OxidEsales\PaymentBase\Model\ModelInterface;

/**
 * Payment customer entity for provider customer ID mapping.
 *
 * Maps to `oe_payments_customer` table.
 * Links an OXID user to the customer id a payment provider keeps for that user.
 *
 * payment-customer-scope: a mapping belongs to one provider and one provider-supplied scope (where the provider's
 * customer id is valid, e.g. a merchant account and mode). payment-base stores both without interpreting them.
 * A record with provider '' and scope '' was written before scoping ("pre-scoping"); its provider adopts it once.
 */
class PaymentCustomer extends AbstractModel implements ModelInterface
{
    public const PROVIDER_MAX_LENGTH = 32;
    public const SCOPE_MAX_LENGTH = 128;

    private string $userId;
    private string $provider;
    private string $scope;
    private ?string $paymentCustomerId;
    private ?string $defaultPaymentMethod;
    private ?string $savedPaymentMethods;
    private bool $billingAgreement;
    private ?DateTimeImmutable $lastPaymentDate;
    private DateTimeImmutable $createdAt;
    private DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        string $userId,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
        string $provider = '',
        string $scope = ''
    ) {
        self::assertFits($provider, $scope);
        $this->id = $id;
        $this->userId = $userId;
        $this->provider = $provider;
        $this->scope = $scope;
        $this->paymentCustomerId = null;
        $this->defaultPaymentMethod = null;
        $this->savedPaymentMethods = null;
        $this->billingAgreement = false;
        $this->lastPaymentDate = null;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    public function getId(): string
    {
        /** @phpstan-ignore-next-line */
        return $this->id;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    /**
     * Written before scoping: no provider, no scope.
     */
    public function isPreScoping(): bool
    {
        return $this->provider === '' && $this->scope === '';
    }

    /**
     * A provider adopts a pre-scoping record once; a scoped record never changes owner.
     */
    public function assignScope(string $provider, string $scope): void
    {
        if (!$this->isPreScoping()) {
            throw new LogicException('Only a pre-scoping payment customer can be assigned a provider and scope');
        }
        if ($provider === '') {
            throw new InvalidArgumentException('A payment customer is assigned to a provider, not to an empty one');
        }
        self::assertFits($provider, $scope);
        $this->provider = $provider;
        $this->scope = $scope;
    }

    public function getPaymentCustomerId(): ?string
    {
        return $this->paymentCustomerId;
    }

    public function setPaymentCustomerId(?string $paymentCustomerId): void
    {
        $this->paymentCustomerId = $paymentCustomerId;
    }

    public function getDefaultPaymentMethod(): ?string
    {
        return $this->defaultPaymentMethod;
    }

    public function setDefaultPaymentMethod(?string $defaultPaymentMethod): void
    {
        $this->defaultPaymentMethod = $defaultPaymentMethod;
    }

    public function getSavedPaymentMethods(): ?string
    {
        return $this->savedPaymentMethods;
    }

    public function setSavedPaymentMethods(?string $savedPaymentMethods): void
    {
        $this->savedPaymentMethods = $savedPaymentMethods;
    }

    public function getBillingAgreement(): bool
    {
        return $this->billingAgreement;
    }

    public function setBillingAgreement(bool $billingAgreement): void
    {
        $this->billingAgreement = $billingAgreement;
    }

    public function getLastPaymentDate(): ?DateTimeImmutable
    {
        return $this->lastPaymentDate;
    }

    public function setLastPaymentDate(?DateTimeImmutable $lastPaymentDate): void
    {
        $this->lastPaymentDate = $lastPaymentDate;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTimeImmutable $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'userId' => $this->userId,
            'provider' => $this->provider,
            'scope' => $this->scope,
            'paymentCustomerId' => $this->paymentCustomerId,
            'defaultPaymentMethod' => $this->defaultPaymentMethod,
            'savedPaymentMethods' => $this->savedPaymentMethods,
            'billingAgreement' => $this->billingAgreement,
            'lastPaymentDate' => $this->lastPaymentDate?->format('Y-m-d H:i:s'),
            'createdAt' => $this->createdAt->format('Y-m-d H:i:s'),
            'updatedAt' => $this->updatedAt->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @phpstan-ignore-next-line */
        $record = new self(
            /** @phpstan-ignore-next-line */
            $data['id'],
            /** @phpstan-ignore-next-line */
            $data['userId'],
            /** @phpstan-ignore-next-line */
            new DateTimeImmutable($data['createdAt']),
            /** @phpstan-ignore-next-line */
            new DateTimeImmutable($data['updatedAt']),
            isset($data['provider']) && is_string($data['provider']) ? $data['provider'] : '',
            isset($data['scope']) && is_string($data['scope']) ? $data['scope'] : ''
        );

        if (isset($data['paymentCustomerId']) && is_string($data['paymentCustomerId'])) {
            $record->paymentCustomerId = $data['paymentCustomerId'];
        }

        if (isset($data['defaultPaymentMethod']) && is_string($data['defaultPaymentMethod'])) {
            $record->defaultPaymentMethod = $data['defaultPaymentMethod'];
        }

        if (isset($data['savedPaymentMethods']) && is_string($data['savedPaymentMethods'])) {
            $record->savedPaymentMethods = $data['savedPaymentMethods'];
        }

        if (isset($data['billingAgreement'])) {
            $record->billingAgreement = (bool) $data['billingAgreement'];
        }

        if (isset($data['lastPaymentDate']) && is_string($data['lastPaymentDate'])) {
            $record->lastPaymentDate = new DateTimeImmutable($data['lastPaymentDate']);
        }

        return $record;
    }

    private static function assertFits(string $provider, string $scope): void
    {
        if (strlen($provider) > self::PROVIDER_MAX_LENGTH) {
            throw new InvalidArgumentException('Payment customer provider is longer than ' . self::PROVIDER_MAX_LENGTH);
        }
        if (strlen($scope) > self::SCOPE_MAX_LENGTH) {
            throw new InvalidArgumentException('Payment customer scope is longer than ' . self::SCOPE_MAX_LENGTH);
        }
    }
}
