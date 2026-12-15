<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use OxidEsales\PaymentBase\Contract\PaymentCustomer;
use OxidEsales\PaymentBase\Repository\DoctrinePaymentCustomerRepository;
use OxidEsales\PaymentBase\Repository\PaymentCustomerAlreadyExistsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * payment-customer-scope UC-01: the mapping is keyed by (user, provider, scope). The provider supplies the scope,
 * the repository only stores and matches it; rows written before scoping have provider '' and scope ''.
 *
 * @since payment-customer-scope v1.0.0
 */
#[CoversClass(DoctrinePaymentCustomerRepository::class)]
final class DoctrinePaymentCustomerRepositoryScopeTest extends TestCase
{
    public function testTheLookupMatchesUserProviderAndScope(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAssociative')
            ->with(
                $this->callback(fn (string $sql): bool => str_contains($sql, 'OXUSERID = :userId')
                    && str_contains($sql, 'OXPROVIDER = :provider')
                    && str_contains($sql, 'OXSCOPE = :scope')),
                ['userId' => 'user_1', 'provider' => 'psp', 'scope' => 'merchant_a:live']
            )
            ->willReturn($this->row(provider: 'psp', scope: 'merchant_a:live'));

        $record = (new DoctrinePaymentCustomerRepository($connection))->findByUserId('user_1', 'psp', 'merchant_a:live');

        self::assertNotNull($record);
        self::assertSame('psp', $record->getProvider());
        self::assertSame('merchant_a:live', $record->getScope());
    }

    public function testAnotherScopeOfTheSameUserIsNotFound(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);

        self::assertNull((new DoctrinePaymentCustomerRepository($connection))->findByUserId('user_1', 'psp', 'merchant_a:test'));
    }

    public function testThePreScopingRowIsTheOneWithoutProviderAndScope(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAssociative')
            ->with($this->anything(), ['userId' => 'user_1', 'provider' => '', 'scope' => ''])
            ->willReturn($this->row(provider: '', scope: ''));

        $record = (new DoctrinePaymentCustomerRepository($connection))->findPreScoping('user_1');

        self::assertNotNull($record);
        self::assertTrue($record->isPreScoping());
    }

    public function testProviderAndScopeAreWritten(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $connection->expects($this->once())->method('insert')->with(
            'oe_payments_customer',
            $this->callback(fn (array $data): bool => $data['OXPROVIDER'] === 'psp' && $data['OXSCOPE'] === 'merchant_a:live')
        );

        (new DoctrinePaymentCustomerRepository($connection))->save($this->customer('psp', 'merchant_a:live'));
    }

    public function testASecondRowForTheSameUserProviderAndScopeIsNamed(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        // Built without its constructor: the signature differs between DBAL 2 (shop) and DBAL 3 (module CI).
        $violation = (new \ReflectionClass(UniqueConstraintViolationException::class))->newInstanceWithoutConstructor();
        $connection->method('insert')->willThrowException($violation);

        $this->expectException(PaymentCustomerAlreadyExistsException::class);

        (new DoctrinePaymentCustomerRepository($connection))->save($this->customer('psp', 'merchant_a:live'));
    }

    private function customer(string $provider, string $scope): PaymentCustomer
    {
        $now = new DateTimeImmutable('2026-12-14 10:00:00');

        return new PaymentCustomer('id_1', 'user_1', $now, $now, $provider, $scope);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $provider, string $scope): array
    {
        return [
            'OXID' => 'id_1',
            'OXUSERID' => 'user_1',
            'OXPROVIDER' => $provider,
            'OXSCOPE' => $scope,
            'OXPAYMENTCUSTOMERID' => 'cust_1',
            'OXDEFAULTPAYMENTMETHOD' => null,
            'OXSAVEDPAYMENTMETHODS' => null,
            'OXBILLINGAGREEMENT' => 0,
            'OXLASTPAYMENTDATE' => null,
            'OXCREATED' => '2026-12-14 10:00:00',
            'OXUPDATED' => '2026-12-14 10:00:00',
        ];
    }
}
