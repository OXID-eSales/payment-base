<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Integration\Checkout\FreeText;

use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\EshopCommunity\Tests\Integration\IntegrationTestCase;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderRequest;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderServiceInterface;
use OxidEsales\PaymentBase\Tests\Integration\Support\CheckoutFixture;
use OxidEsales\PaymentBase\Tests\Integration\Support\FreshServiceContainer;
use PHPUnit\Framework\Attributes\Group;

/**
 * The free-text seam changes two methods of payment-base's Order extension (cancelOrder() and getDelAddressInfo()).
 * An ordinary checkout order must come out as before: its stock comes back on a cancel, its selected delivery address
 * is kept, also after a free-text order was written in the same process. And a free-text order must not take the
 * delivery address a session of somebody else names.
 */
#[Group('integration')]
final class FreeTextRegressionTest extends IntegrationTestCase
{
    use CheckoutFixture;

    private ?ContainerFactory $containerBeforeTest = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->containerBeforeTest = FreshServiceContainer::refresh();
    }

    public function tearDown(): void
    {
        Registry::getSession()->deleteVariable('deladrid');
        unset($_POST['sDeliveryAddressMD5']);
        parent::tearDown();
        FreshServiceContainer::restore($this->containerBeforeTest);
    }

    public function testOrdinaryOrder_Cancel_StillGivesTheStockBackAndStornosTheLine(): void
    {
        $user = $this->createFixtureUser('ftreg_stock');
        $this->putOneArticleInBasketFor($user);
        $_POST['sDeliveryAddressMD5'] = $user->getEncodedDeliveryAddress();
        $orderId = $this->createOrderFor($user);
        $articleId = (string) DatabaseProvider::getDb()
            ->getOne('SELECT OXARTID FROM oxorderarticles WHERE OXORDERID = ?', [$orderId]);
        self::assertNotSame('', $articleId, 'an ordinary line has its article');
        self::assertSame(99.0, $this->stockOf($articleId), 'the order took one unit');

        $this->loadOrder($orderId)->cancelOrder();

        self::assertSame(100.0, $this->stockOf($articleId), 'the cancel gave the unit back');
        $lineStorno = DatabaseProvider::getDb()
            ->getOne('SELECT OXSTORNO FROM oxorderarticles WHERE OXORDERID = ?', [$orderId]);
        self::assertSame(1, (int) $lineStorno);
        self::assertSame(1, (int) $this->loadOrder($orderId)->getFieldData('oxstorno'));
    }

    public function testFreeTextOrder_TakesNoDeliveryAddressThatTheSessionNames(): void
    {
        $customer = $this->createFixtureUser('ftreg_own');
        $stranger = $this->createFixtureUser('ftreg_stranger');
        $this->createFixturePayment();
        $foreignAddress = $this->createFixtureDeliveryAddress($stranger);
        Registry::getSession()->setVariable('deladrid', $foreignAddress->getId());

        $result = $this->service()->open($this->request($customer, 'key-address'));

        $order = $this->loadOrder($result->orderId);
        $deliveryName = $order->getFieldData('oxdellname');
        self::assertNotSame('Selected-Del-Last', $deliveryName, 'the stranger\'s address is not used');
        self::assertSame($order->getFieldData('oxbilllname'), $deliveryName, 'shipping is billing');
        self::assertSame('Bill-Last', $order->getFieldData('oxdellname'));
    }

    public function testOrdinaryOrder_AfterAFreeTextOrder_StillKeepsTheSelectedDeliveryAddress(): void
    {
        $customer = $this->createFixtureUser('ftreg_after');
        $this->createFixturePayment();
        $this->service()->open($this->request($customer, 'key-before-checkout'));
        $this->putOneArticleInBasketFor($customer);
        $address = $this->createFixtureDeliveryAddress($customer);
        Registry::getSession()->setVariable('deladrid', $address->getId());
        $_POST['sDeliveryAddressMD5'] = $customer->getEncodedDeliveryAddress() . $address->getEncodedDeliveryAddress();

        $order = $this->loadOrder($this->createOrderFor($customer));

        self::assertSame('Selected-Del-Last', $order->getFieldData('oxdellname'));
    }

    private function request(User $customer, string $key): FreeTextOrderRequest
    {
        return new FreeTextOrderRequest(
            (string) $customer->getId(),
            (int) Registry::getConfig()->getShopId(),
            'e2e_sa_payment',
            new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900),
            $key,
            'merchant_charge'
        );
    }

    private function service(): FreeTextOrderServiceInterface
    {
        /** @var FreeTextOrderServiceInterface $service */
        $service = ContainerFactory::getInstance()->getContainer()->get(FreeTextOrderServiceInterface::class);

        return $service;
    }

    private function stockOf(string $articleId): float
    {
        return (float) DatabaseProvider::getDb()->getOne('SELECT OXSTOCK FROM oxarticles WHERE OXID = ?', [$articleId]);
    }
}
