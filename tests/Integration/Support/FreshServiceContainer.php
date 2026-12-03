<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Integration\Support;

use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use ReflectionClass;

/**
 * IntegrationTestCase opens its transaction on a database connection it creates anew for every test, but the
 * container keeps the services of the first test - and with them the Doctrine connection they were built with. From
 * the second test on, a repository writes over that old connection, outside the test's transaction: the rows stay in
 * the database after the rollback, and the test cannot see them either.
 *
 * Dropping the factory instance makes the next getContainer() load the compiled container again (from the cache file,
 * no recompile: `resetContainer()` would invalidate the cache for every other process) and build the services anew,
 * on the connection of the running test. The factory of before the test comes back in tearDown: later test classes
 * (OxidShopOrderServiceHeadlessDoubleSubmitTest) depend on the container they would have had without this.
 */
final class FreshServiceContainer
{
    /**
     * @return ContainerFactory|null the factory of before the call, for {@see restore()}
     */
    public static function refresh(): ?ContainerFactory
    {
        $factory = new ReflectionClass(ContainerFactory::class);
        /** @var ContainerFactory|null $previous */
        $previous = $factory->getStaticPropertyValue('instance');
        $factory->setStaticPropertyValue('instance', null);

        return $previous;
    }

    public static function restore(?ContainerFactory $previous): void
    {
        (new ReflectionClass(ContainerFactory::class))->setStaticPropertyValue('instance', $previous);
    }
}
