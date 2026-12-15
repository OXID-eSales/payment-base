<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Integration\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\EshopCommunity\Internal\Framework\Database\ConnectionProviderInterface;
use OxidEsales\EshopCommunity\Tests\Integration\IntegrationTestCase;
use OxidEsales\PaymentBase\Contract\PaymentCustomer;
use OxidEsales\PaymentBase\Repository\DoctrinePaymentCustomerRepository;
use OxidEsales\PaymentBase\Repository\PaymentCustomerAlreadyExistsException;
use PHPUnit\Framework\Attributes\Group;

/**
 * payment-customer-scope UC-01 on a real MySQL: the unique key (OXUSERID, OXPROVIDER, OXSCOPE) lets one user keep a
 * row per provider and scope, refuses a second row for the same triple, and lets a provider adopt a pre-scoping row.
 *
 * @since payment-customer-scope v1.0.0
 */
#[Group('integration')]
#[Group('database')]
final class PaymentCustomerScopeIntegrationTest extends IntegrationTestCase
{
    private Connection $connection;
    private DoctrinePaymentCustomerRepository $repository;
    private string $userId;

    public function setUp(): void
    {
        parent::setUp();

        /** @var ConnectionProviderInterface $connectionProvider */
        $connectionProvider = ContainerFactory::getInstance()->getContainer()->get(ConnectionProviderInterface::class);
        $this->connection = $connectionProvider->get();
        $this->repository = new DoctrinePaymentCustomerRepository($this->connection);
        $this->userId = substr(md5(uniqid('pcs_user', true)), 0, 32);
    }

    public function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM oe_payments_customer WHERE OXUSERID = ?', [$this->userId]);
        parent::tearDown();
    }

    public function testOneUserKeepsARowPerProviderAndScope(): void
    {
        $this->repository->save($this->customer('psp', 'merchant_a:test', 'cust_test'));
        $this->repository->save($this->customer('psp', 'merchant_a:live', 'cust_live'));
        $this->repository->save($this->customer('other', 'merchant_a:live', 'cust_other'));

        self::assertSame('cust_test', $this->repository->findByUserId($this->userId, 'psp', 'merchant_a:test')?->getPaymentCustomerId());
        self::assertSame('cust_live', $this->repository->findByUserId($this->userId, 'psp', 'merchant_a:live')?->getPaymentCustomerId());
        self::assertSame('cust_other', $this->repository->findByUserId($this->userId, 'other', 'merchant_a:live')?->getPaymentCustomerId());
        self::assertNull($this->repository->findByUserId($this->userId, 'psp', 'merchant_b:live'));
        self::assertNull($this->repository->findPreScoping($this->userId));
    }

    public function testASecondRowForTheSameUserProviderAndScopeIsRefusedAndTheFirstIsKept(): void
    {
        $this->repository->save($this->customer('psp', 'merchant_a:live', 'cust_first'));

        try {
            $this->repository->save($this->customer('psp', 'merchant_a:live', 'cust_second'));
            self::fail('A second row for the same user, provider and scope was accepted');
        } catch (PaymentCustomerAlreadyExistsException $e) {
            self::assertSame($this->userId, $e->userId);
        }

        self::assertSame('cust_first', $this->repository->findByUserId($this->userId, 'psp', 'merchant_a:live')?->getPaymentCustomerId());
    }

    public function testAProviderAdoptsThePreScopingRow(): void
    {
        $this->repository->save($this->customer('', '', 'cust_before_scoping'));

        $record = $this->repository->findPreScoping($this->userId);
        self::assertNotNull($record);
        $record->assignScope('psp', 'merchant_a:live');
        $this->repository->save($record);

        self::assertNull($this->repository->findPreScoping($this->userId));
        self::assertSame(
            'cust_before_scoping',
            $this->repository->findByUserId($this->userId, 'psp', 'merchant_a:live')?->getPaymentCustomerId()
        );
    }

    private function customer(string $provider, string $scope, string $customerId): PaymentCustomer
    {
        $now = new DateTimeImmutable();
        $record = new PaymentCustomer(md5(uniqid('pcs_row', true)), $this->userId, $now, $now, $provider, $scope);
        $record->setPaymentCustomerId($customerId);

        return $record;
    }
}
