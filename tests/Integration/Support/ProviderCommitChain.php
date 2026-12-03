<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Integration\Support;

use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\PaymentBase\EventSystem\EventDispatcherInterface;
use OxidEsales\PaymentBase\EventSystem\Handler\ContractCommitmentHandler;
use OxidEsales\PaymentBase\EventSystem\Handler\HandlerInterface;
use OxidEsales\PaymentBase\EventSystem\Handler\PaymentAuthorizedEventHandler;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\Service\OrderPaymentStateServiceInterface;

/**
 * payment-base ships the handlers of the commit chain (PaymentAuthorizedEventHandler, ContractCommitmentHandler) but
 * does not tag them: each provider module tags them in its own services.yaml. A shop that has no provider module - the
 * CI shop, which installs payment-base alone - has an event dispatcher with no listener, and
 * ContractCommitService::commit() ends with "pending". A shop with provider modules (the dev shop) has the chain, and
 * the same test passes there.
 *
 * This puts the two handlers on the dispatcher of the running container, wired as the providers wire them, so the test
 * runs the same chain in every shop. On a shop that has the chain already, the handlers run twice; the second run
 * finds the contract committed and does nothing.
 */
final class ProviderCommitChain
{
    private const AUTHORIZED_PRIORITY = 90;

    private const COMMITMENT_PRIORITY = 80;

    public static function register(): void
    {
        $container = ContainerFactory::getInstance()->getContainer();
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $container->get(EventDispatcherInterface::class);
        /** @var ContractRepositoryInterface $contracts */
        $contracts = $container->get(ContractRepositoryInterface::class);
        /** @var OrderPaymentStateServiceInterface $paymentState */
        $paymentState = $container->get(OrderPaymentStateServiceInterface::class);

        $authorized = new PaymentAuthorizedEventHandler($contracts, $dispatcher, $paymentState);
        $commitment = new ContractCommitmentHandler($contracts, $paymentState, $dispatcher);
        self::listen($dispatcher, $authorized, self::AUTHORIZED_PRIORITY);
        self::listen($dispatcher, $commitment, self::COMMITMENT_PRIORITY);
    }

    private static function listen(
        EventDispatcherInterface $dispatcher,
        HandlerInterface $handler,
        int $priority
    ): void {
        $dispatcher->addListener($handler::getHandledEventClass(), $handler->handle(...), $priority);
    }
}
