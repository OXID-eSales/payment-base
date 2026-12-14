<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Integration\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\EshopCommunity\Internal\Framework\Database\ConnectionProviderInterface;
use OxidEsales\PaymentBase\Migrations\Version20261214120000;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * payment-customer-scope UC-01 AC-01, AC-02, AC-06: the migration on a table holding rows written before the update.
 * Every row becomes a pre-scoping row with its customer id untouched, the unique key moves to (user, provider, scope),
 * and a second run plans nothing. DDL commits implicitly in MySQL, so the test leaves the schema migrated (as found)
 * and removes its own rows; it refuses to run when another user already has two rows (down() would fail on them).
 *
 * @since payment-customer-scope v1.0.0
 */
#[Group('integration')]
#[Group('database')]
#[Group('migration')]
final class PaymentCustomerScopeMigrationTest extends TestCase
{
    private const TABLE = 'oe_payments_customer';

    private Connection $connection;
    /** @var list<string> */
    private array $userIds = [];

    protected function setUp(): void
    {
        /** @var ConnectionProviderInterface $connectionProvider */
        $connectionProvider = ContainerFactory::getInstance()->getContainer()->get(ConnectionProviderInterface::class);
        $this->connection = $connectionProvider->get();

        if (!class_exists(Version20261214120000::class)) {
            require_once __DIR__ . '/../../../migration/data/Version20261214120000.php';
        }

        $usersWithSeveralRows = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT OXUSERID FROM ' . self::TABLE . ' GROUP BY OXUSERID HAVING COUNT(*) > 1) AS multi'
        );
        if ($usersWithSeveralRows > 0) {
            self::markTestSkipped('The table already holds several rows for one user; down() cannot restore UK_USER here');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $userId) {
            $this->connection->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE OXUSERID = ?', [$userId]);
        }
        // Leave the schema migrated, whatever happened in the test.
        $this->apply('up');
    }

    public function testRowsWrittenBeforeTheUpdateBecomePreScopingRowsWithTheirCustomerIdUntouched(): void
    {
        $this->apply('down');
        self::assertFalse($this->table()->hasColumn('OXSCOPE'), 'down() did not restore the pre-update table');

        $userA = $this->insertPreUpdateRow('cust_a');
        $userB = $this->insertPreUpdateRow('cust_b');

        $this->apply('up');

        $table = $this->table();
        self::assertTrue($table->hasColumn('OXPROVIDER'));
        self::assertTrue($table->hasColumn('OXSCOPE'));
        self::assertTrue($table->hasIndex('UK_USER_PROVIDER_SCOPE'));
        self::assertFalse($table->hasIndex('UK_USER'));
        self::assertSame(
            ['OXUSERID', 'OXPROVIDER', 'OXSCOPE'],
            array_map('strtoupper', $table->getIndex('UK_USER_PROVIDER_SCOPE')->getColumns())
        );
        foreach ([$userA => 'cust_a', $userB => 'cust_b'] as $userId => $customerId) {
            $row = $this->connection->fetchAssociative(
                'SELECT OXPROVIDER, OXSCOPE, OXPAYMENTCUSTOMERID FROM ' . self::TABLE . ' WHERE OXUSERID = ?',
                [$userId]
            );
            self::assertSame(['OXPROVIDER' => '', 'OXSCOPE' => '', 'OXPAYMENTCUSTOMERID' => $customerId], $row);
        }
    }

    public function testASecondRunPlansNothing(): void
    {
        $this->apply('up');

        self::assertSame([], $this->plan('up'));
    }

    public function testTheMigrationCallsNoProviderAndLoopsOverNoRows(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../migration/data/Version20261214120000.php');

        self::assertDoesNotMatchRegularExpression('/stripe|paypal|mollie/i', $source);
        self::assertDoesNotMatchRegularExpression('/\b(foreach|while|for)\s*\(|fetchAll|curl_|Http|Client/', $source);
    }

    private function insertPreUpdateRow(string $customerId): string
    {
        $userId = md5(uniqid('pcs_mig_user', true));
        $this->userIds[] = $userId;
        $this->connection->insert(self::TABLE, [
            'OXID' => md5(uniqid('pcs_mig_row', true)),
            'OXUSERID' => $userId,
            'OXPAYMENTCUSTOMERID' => $customerId,
            'OXBILLINGAGREEMENT' => 0,
            'OXCREATED' => '2026-12-01 10:00:00',
            'OXUPDATED' => '2026-12-01 10:00:00',
        ]);

        return $userId;
    }

    private function apply(string $direction): void
    {
        foreach ($this->plan($direction) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /**
     * @return list<string>
     */
    private function plan(string $direction): array
    {
        $migration = new Version20261214120000($this->connection, new NullLogger());
        $migration->{$direction}($this->schema());

        return array_map(static fn ($query): string => (string) $query->getStatement(), $migration->getSql());
    }

    /**
     * The schema the migration sees, reduced to the one table it touches (other shop tables hold enum columns).
     */
    private function schema(): Schema
    {
        $this->connection->getDatabasePlatform()->registerDoctrineTypeMapping('enum', 'string');
        $manager = method_exists($this->connection, 'createSchemaManager')
            ? $this->connection->createSchemaManager()
            : $this->connection->getSchemaManager();
        $table = method_exists($manager, 'introspectTable')
            ? $manager->introspectTable(self::TABLE)
            : $manager->listTableDetails(self::TABLE);

        return new Schema([$table]);
    }

    private function table(): \Doctrine\DBAL\Schema\Table
    {
        return $this->schema()->getTable(self::TABLE);
    }
}
