<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * payment-customer-scope: the provider customer mapping is keyed by (user, provider, scope) instead of the user alone.
 * The provider supplies the scope (where its customer ids are valid); payment-base stores it without interpreting it.
 *
 * Light on a running shop: two columns with a '' default (existing rows become "pre-scoping" rows, adopted lazily by
 * their provider), one unique index swapped. No provider call, no per-row loop; every step is guarded, so a second
 * run changes nothing.
 *
 * @since payment-customer-scope v1.0.0
 */
final class Version20261214120000 extends AbstractMigration
{
    private const TABLE = 'oe_payments_customer';
    private const OLD_UNIQUE = 'UK_USER';
    private const NEW_UNIQUE = 'UK_USER_PROVIDER_SCOPE';

    public function getDescription(): string
    {
        return 'oe_payments_customer: OXPROVIDER + OXSCOPE, unique (OXUSERID, OXPROVIDER, OXSCOPE) (payment-customer-scope)';
    }

    public function up(Schema $schema): void
    {
        $this->platform->registerDoctrineTypeMapping('enum', 'string');
        if (!$schema->hasTable(self::TABLE)) {
            return;
        }
        $table = $schema->getTable(self::TABLE);

        if (!$table->hasColumn('OXPROVIDER')) {
            $this->addSql(
                'ALTER TABLE ' . self::TABLE . " ADD COLUMN OXPROVIDER VARCHAR(32) NOT NULL DEFAULT ''"
                . " COMMENT 'Provider that owns the customer id; empty = written before scoping' AFTER OXUSERID"
            );
        }
        if (!$table->hasColumn('OXSCOPE')) {
            $this->addSql(
                'ALTER TABLE ' . self::TABLE . " ADD COLUMN OXSCOPE VARCHAR(128) NOT NULL DEFAULT ''"
                . " COMMENT 'Provider-supplied scope the customer id is valid in; empty = written before scoping' AFTER OXPROVIDER"
            );
        }
        if (!$table->hasIndex(self::NEW_UNIQUE)) {
            $this->addSql(
                'ALTER TABLE ' . self::TABLE . ' ADD UNIQUE INDEX ' . self::NEW_UNIQUE . ' (OXUSERID, OXPROVIDER, OXSCOPE)'
            );
        }
        if ($table->hasIndex(self::OLD_UNIQUE)) {
            $this->addSql('ALTER TABLE ' . self::TABLE . ' DROP INDEX ' . self::OLD_UNIQUE);
        }
    }

    public function down(Schema $schema): void
    {
        $this->platform->registerDoctrineTypeMapping('enum', 'string');
        if (!$schema->hasTable(self::TABLE)) {
            return;
        }
        $table = $schema->getTable(self::TABLE);

        // Only reversible while every user still has one row; otherwise UK_USER cannot be restored without losing data.
        if (!$table->hasIndex(self::OLD_UNIQUE)) {
            $this->addSql('ALTER TABLE ' . self::TABLE . ' ADD UNIQUE INDEX ' . self::OLD_UNIQUE . ' (OXUSERID)');
        }
        if ($table->hasIndex(self::NEW_UNIQUE)) {
            $this->addSql('ALTER TABLE ' . self::TABLE . ' DROP INDEX ' . self::NEW_UNIQUE);
        }
        if ($table->hasColumn('OXSCOPE')) {
            $this->addSql('ALTER TABLE ' . self::TABLE . ' DROP COLUMN OXSCOPE');
        }
        if ($table->hasColumn('OXPROVIDER')) {
            $this->addSql('ALTER TABLE ' . self::TABLE . ' DROP COLUMN OXPROVIDER');
        }
    }
}
