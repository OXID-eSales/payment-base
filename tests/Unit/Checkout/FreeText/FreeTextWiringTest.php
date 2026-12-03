<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Checkout\FreeText;

use OxidEsales\PaymentBase\Adapter\EarlyOrderWriterInterface;
use OxidEsales\PaymentBase\Adapter\OxidFreeTextEarlyOrderWriter;
use OxidEsales\PaymentBase\EventSystem\Handler\EarlyOrderCreationHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The free-text service calls its own EarlyOrderCreationHandler instance. If that instance were tagged
 * `payment.event_handler` (or autoconfigured into the tag), every ContractDraftCompletedEvent of every checkout would
 * reach it and the order would be made twice - once by the checkout's writer, once by the free-text writer, which
 * refuses a contract that has no line. These tests read services.yaml, so the guard needs no shop.
 */
final class FreeTextWiringTest extends TestCase
{
    private const HANDLER_ID = 'oe.payment_base.free_text_early_order_handler';

    /** @var array<string, mixed> */
    private array $services;

    protected function setUp(): void
    {
        $definitions = Yaml::parseFile(dirname(__DIR__, 4) . '/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($definitions);
        /** @var array<string, mixed> $services */
        $services = $definitions['services'];
        $this->services = $services;
    }

    public function testTheFreeTextHandlerInstanceIsTheExistingClassWithNoTagAndNoAutoconfiguration(): void
    {
        $definition = $this->definition(self::HANDLER_ID);

        self::assertSame(EarlyOrderCreationHandler::class, $definition['class']);
        self::assertArrayNotHasKey('tags', $definition, 'a tagged instance would make every checkout order twice');
        self::assertFalse($definition['autoconfigure']);
        self::assertFalse($definition['autowire']);
    }

    public function testTheFreeTextHandlerInstanceIsWiredWithTheFreeTextWriterOnly(): void
    {
        $arguments = $this->definition(self::HANDLER_ID)['arguments'];
        self::assertIsArray($arguments);

        self::assertSame('@' . OxidFreeTextEarlyOrderWriter::class, $arguments['$earlyOrders']);
    }

    public function testTheCheckoutsEarlyOrderWriterStaysTheOneTheyHad(): void
    {
        $alias = $this->definition(EarlyOrderWriterInterface::class);

        self::assertSame('OxidEsales\PaymentBase\Adapter\EarlyOrderWriter', $alias['alias']);
        self::assertArrayNotHasKey(
            'tags',
            $this->definition(OxidFreeTextEarlyOrderWriter::class),
            'the free-text writer is no listener'
        );
    }

    /** @return array<string, mixed> */
    private function definition(string $id): array
    {
        self::assertArrayHasKey($id, $this->services, $id . ' is defined in services.yaml');
        $definition = $this->services[$id];
        self::assertIsArray($definition);
        /** @var array<string, mixed> $definition */

        return $definition;
    }
}
