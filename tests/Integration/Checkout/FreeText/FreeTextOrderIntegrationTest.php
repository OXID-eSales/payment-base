<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Integration\Checkout\FreeText;

use Doctrine\DBAL\Connection;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\EshopCommunity\Internal\Framework\Database\ConnectionProviderInterface;
use OxidEsales\EshopCommunity\Tests\Integration\IntegrationTestCase;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderException;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderRequest;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderResult;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderServiceInterface;
use OxidEsales\PaymentBase\Contract\ContractCondition;
use OxidEsales\PaymentBase\Contract\ContractTerminationServiceInterface;
use OxidEsales\PaymentBase\Contract\TerminationOutcome;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\Service\Commit\ContractCommitServiceInterface;
use OxidEsales\PaymentBase\Service\Commit\PaymentConfirmation;
use OxidEsales\PaymentBase\Tests\Integration\Support\CheckoutFixture;
use OxidEsales\PaymentBase\Tests\Integration\Support\FreshServiceContainer;
use OxidEsales\PaymentBase\Tests\Integration\Support\ProviderCommitChain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * An order and its contract from one free-text line, against the real shop database. Every write happens inside
 * IntegrationTestCase's transaction and is rolled back in tearDown(): the order, its line, the payment row, the
 * contract, the idempotency record and the scope row leave nothing behind.
 */
#[Group('integration')]
final class FreeTextOrderIntegrationTest extends IntegrationTestCase
{
    use CheckoutFixture;

    private const PAYMENT_ID = 'e2e_sa_payment';

    /** The customers of these tests (CheckoutFixture builds `e2e_su_` + the suffix given). */
    private const CUSTOMER_PREFIX = 'e2e_su_ft_';

    /** Tables with an OXUSERID column that these tests write. */
    private const CUSTOMER_TABLES = ['oxorder', 'oxuserpayments', 'oe_payments_contract', 'oe_payments_sessions'];

    /** The idempotency rows of the free-text keys and of the early-order claims, since the test started. */
    private const OWN_KEYS = "OXOPERATION IN ('free-text-order', 'early-order-create') AND OXCREATED >= :since";

    private const COUNTED_TABLES = [
        'oxorder', 'oxorderarticles', 'oxuserpayments', 'oe_payments_contract', 'oe_payments_idempotency',
        'oe_payments_sessions',
    ];

    private Connection $doctrine;

    private string $startedAt;

    private ?ContainerFactory $containerBeforeTest = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->containerBeforeTest = FreshServiceContainer::refresh();
        /** @var ConnectionProviderInterface $provider */
        $provider = ContainerFactory::getInstance()->getContainer()->get(ConnectionProviderInterface::class);
        $this->doctrine = $provider->get();
        $this->startedAt = date('Y-m-d H:i:s', time() - 1);
    }

    /**
     * The rollback of IntegrationTestCase is the cleanup. Afterwards the test proves it: a row of these customers or
     * of the free-text key and scope records that is still there was committed by something, and is deleted so that a
     * failing run does not leave junk behind.
     */
    public function tearDown(): void
    {
        parent::tearDown();

        $left = $this->leftoverRows();
        $this->deleteLeftoverRows();

        FreshServiceContainer::restore($this->containerBeforeTest);

        self::assertSame([], array_filter($left), 'rows were left in the database: ' . json_encode($left));
    }

    public function testOpen_WritesOneOrderWithOneLineAndTheExactTotal(): void
    {
        $user = $this->customer('total');

        $result = $this->open($user, 'key-total', grossMinor: 1999);

        $order = $this->orderRow($result->orderId);
        self::assertSame(19.99, (float) $order['OXTOTALORDERSUM']);
        self::assertSame(19.99, (float) $order['OXTOTALBRUTSUM']);
        self::assertSame(16.8, (float) $order['OXTOTALNETSUM']);
        self::assertSame(19.0, (float) $order['OXARTVAT1']);
        self::assertSame(3.19, (float) $order['OXARTVATPRICE1']);
        self::assertSame('EUR', $order['OXCURRENCY']);
        self::assertSame('NOT_FINISHED', $order['OXTRANSSTATUS']);
        self::assertSame(self::PAYMENT_ID, $order['OXPAYMENTTYPE']);

        $lines = $this->orderLines($result->orderId);
        self::assertCount(1, $lines);
        self::assertSame('Consulting for December', $lines[0]['OXTITLE']);
        self::assertSame(1.0, (float) $lines[0]['OXAMOUNT']);
        self::assertSame(19.99, (float) $lines[0]['OXBRUTPRICE']);
        self::assertSame(19.99, (float) $lines[0]['OXBPRICE']);
        self::assertSame(16.8, (float) $lines[0]['OXNETPRICE']);
        self::assertSame(3.19, (float) $lines[0]['OXVATPRICE']);
        self::assertSame(19.0, (float) $lines[0]['OXVAT']);
        self::assertSame('', $lines[0]['OXARTID'], 'no catalog article behind the line');
        self::assertSame(0, (int) $lines[0]['OXSTORNO']);
    }

    public function testOpen_NoCostsNoVoucher(): void
    {
        $result = $this->open($this->customer('costs'), 'key-costs');

        $order = $this->orderRow($result->orderId);
        $costColumns = ['OXDELCOST', 'OXPAYCOST', 'OXWRAPCOST', 'OXGIFTCARDCOST', 'OXVOUCHERDISCOUNT', 'OXDISCOUNT'];
        foreach ($costColumns as $column) {
            self::assertSame(0.0, (float) $order[$column], $column);
        }
        self::assertSame('', $order['OXDELTYPE']);
        $vouchers = DatabaseProvider::getDb()
            ->getOne('SELECT COUNT(*) FROM oxvouchers WHERE OXORDERID = ?', [$result->orderId]);
        self::assertSame(0, (int) $vouchers);
    }

    public function testOpen_OrderBelongsToCustomerAndShopAndHasANumber(): void
    {
        $user = $this->customer('owner');

        $result = $this->open($user, 'key-owner');

        $order = $this->orderRow($result->orderId);
        self::assertSame($user->getId(), $order['OXUSERID']);
        self::assertSame((int) Registry::getConfig()->getShopId(), (int) $order['OXSHOPID']);
        self::assertGreaterThan(0, (int) $order['OXORDERNR']);
        self::assertSame((string) $order['OXORDERNR'], $result->orderNumber);
        self::assertSame('Bill-First', $order['OXBILLFNAME']);
        self::assertSame('Bill Street', $order['OXBILLSTREET']);
        self::assertSame('Bill-First', $order['OXDELFNAME'], 'shipping is the billing address');
        self::assertSame('ORDERFOLDER_NEW', $order['OXFOLDER']);
        self::assertNotSame('0000-00-00 00:00:00', $order['OXORDERDATE']);
    }

    public function testOpen_TheOrderLoadsLikeAnyOrderInTheShopAndListsOneProduct(): void
    {
        $result = $this->open($this->customer('admin'), 'key-admin');

        $order = oxNew(Order::class);
        self::assertTrue($order->load($result->orderId), 'the admin order list and detail load the order');
        $products = $order->getOrderArticles();
        self::assertCount(1, $products, 'the Products tab of the order shows one line');
        foreach ($products as $product) {
            self::assertSame('Consulting for December', $product->getFieldData('oxtitle'));
        }
        self::assertSame(19.99, (float) $order->getFieldData('oxtotalordersum'));
    }

    public function testOpen_NoStockNoCatalogArticleChange(): void
    {
        $before = $this->catalogFingerprint();

        $result = $this->open($this->customer('stock'), 'key-stock');

        self::assertSame($before, $this->catalogFingerprint());
        $this->terminations()->cancel($result->contract, 'declined');
        self::assertSame($before, $this->catalogFingerprint(), 'a cancel gives no stock back that was never taken');
    }

    public function testOpen_ContractIsPendingWithTheConditionOfACheckoutContract(): void
    {
        $user = $this->customer('contract');

        $result = $this->open($user, 'key-contract');

        $contract = $this->contracts()->findByOrderId($result->orderId);
        self::assertNotNull($contract);
        self::assertSame($result->contract->getId(), $contract->getId());
        self::assertSame('pending', $contract->getStateValue());
        self::assertSame($result->orderId, $contract->getOrderId());
        self::assertSame($user->getId(), $contract->getUserId());
        self::assertSame((int) Registry::getConfig()->getShopId(), $contract->getShopId());
        self::assertSame(19.99, $contract->getAmount());
        self::assertSame('EUR', $contract->getCurrency());
        self::assertSame(
            [ContractCondition::TYPE_PAYMENT_AUTHORIZED],
            array_map(static fn (ContractCondition $c): string => $c->getType(), $contract->getConditions())
        );
        self::assertSame('merchant_charge', $contract->getMetadata('channel'));
        self::assertSame($result->orderNumber, $contract->getMetadata('order_number'));
        self::assertNull($contract->getProvider(), 'the provider module sets its own provider');
    }

    public function testOpen_SameKeyTwice_OneOrderOneContract(): void
    {
        $user = $this->customer('twice');

        $first = $this->open($user, 'key-twice');
        $second = $this->open($user, 'key-twice');

        self::assertFalse($first->replayed);
        self::assertTrue($second->replayed);
        self::assertSame($first->orderId, $second->orderId);
        self::assertSame($first->contract->getId(), $second->contract->getId());
        self::assertSame($first->orderNumber, $second->orderNumber);
        self::assertSame(1, $this->rowsWhere('oxorder', 'OXUSERID', (string) $user->getId()));
        self::assertSame(1, $this->contractsOf($user));
        self::assertSame(1, $this->rowsWhere('oxorderarticles', 'OXORDERID', $first->orderId));
    }

    public function testOpen_TwoKeysForTheSameCustomer_TwoOrdersTwoContracts(): void
    {
        $user = $this->customer('two');

        $first = $this->open($user, 'key-one');
        $second = $this->open($user, 'key-two');

        self::assertNotSame($first->orderId, $second->orderId);
        self::assertNotSame($first->contract->getId(), $second->contract->getId());
        self::assertNotSame($first->orderNumber, $second->orderNumber);
        self::assertSame(2, $this->contractsOf($user));
        self::assertSame('pending', $this->contracts()->findByOrderId($second->orderId)?->getStateValue());
    }

    public function testOpen_SameKeyOtherAmount_IsRefusedAndOneOrderStays(): void
    {
        $user = $this->customer('reused');
        $this->open($user, 'key-reused', grossMinor: 1999);

        $this->assertRefused(
            FreeTextOrderException::IDEMPOTENCY_KEY_REUSED,
            fn () => $this->open($user, 'key-reused', grossMinor: 2000)
        );

        self::assertSame(1, $this->rowsWhere('oxorder', 'OXUSERID', (string) $user->getId()));
    }

    public function testOpen_SameKeyForTwoCustomers_TwoOrders(): void
    {
        $first = $this->open($this->customer('a'), 'shared-key');
        $second = $this->open($this->customer('b'), 'shared-key');

        self::assertNotSame($first->orderId, $second->orderId);
        self::assertFalse($second->replayed);
    }

    public function testOpen_ThenProviderConfirms_CommitsTheContractAndMarksTheOrderPaid(): void
    {
        ProviderCommitChain::register();
        $user = $this->customer('settle');
        $result = $this->open($user, 'key-settle');
        $contract = $result->contract;
        $contract->setProvider('testpsp', 'PSP-ORDER-1');
        $this->contracts()->save($contract);

        $outcome = $this->commits()->commit(new PaymentConfirmation(
            (string) $contract->getId(),
            'testpsp',
            'AUTH-1',
            'PSP-ORDER-1',
            19.99,
            'EUR',
            source: 'integration_test',
        ));

        self::assertTrue($outcome->isSettled(), 'the one money path takes the contract: ' . json_encode($outcome));
        $order = $this->orderRow($result->orderId);
        self::assertNotContains((string) $order['OXPAID'], ['', '0000-00-00 00:00:00'], 'the order is marked paid');
        self::assertNotSame('NOT_FINISHED', $order['OXTRANSSTATUS']);
        self::assertSame(0, (int) $order['OXSTORNO']);
        self::assertSame(19.99, (float) $order['OXTOTALORDERSUM'], 'paying changes no total');
        $state = $this->contracts()->findByOrderId($result->orderId)?->getStateValue();
        self::assertContains($state, ['committed', 'fulfilled']);
    }

    public function testOpen_ProviderConfirmsAnotherAmount_IsRefusedAndTheOrderStaysUnpaid(): void
    {
        $result = $this->open($this->customer('mismatch'), 'key-mismatch');
        $result->contract->setProvider('testpsp', 'PSP-ORDER-2');
        $this->contracts()->save($result->contract);

        $outcome = $this->commits()->commit(new PaymentConfirmation(
            (string) $result->contract->getId(),
            'testpsp',
            'AUTH-2',
            'PSP-ORDER-2',
            19.98,
            'EUR',
            source: 'integration_test',
        ));

        self::assertFalse($outcome->isSettled());
        self::assertContains((string) $this->orderRow($result->orderId)['OXPAID'], ['', '0000-00-00 00:00:00']);
    }

    public function testOpen_ThenCancel_StornosTheOrderAndLeavesNoPaidOrder(): void
    {
        $user = $this->customer('cancel');
        $result = $this->open($user, 'key-cancel');

        $outcome = $this->terminations()->cancel($result->contract, 'provider_declined');

        self::assertSame(TerminationOutcome::Terminated, $outcome);
        $contract = $this->contracts()->findByOrderId($result->orderId);
        self::assertSame('cancelled', $contract?->getStateValue());
        $order = $this->orderRow($result->orderId);
        self::assertSame(1, (int) $order['OXSTORNO']);
        self::assertSame('CANCELLED', $order['OXTRANSSTATUS']);
        self::assertContains((string) $order['OXPAID'], ['', '0000-00-00 00:00:00']);
        $line = $this->orderLines($result->orderId)[0];
        self::assertSame(1, (int) $line['OXSTORNO'], 'the line is stornoed with the order');
    }

    public function testOpen_ThenFail_AlsoStornosTheOrderAndLeavesNoPaidOrder(): void
    {
        $result = $this->open($this->customer('fail'), 'key-fail');

        $outcome = $this->terminations()->fail($result->contract, 'provider_error');

        self::assertSame(TerminationOutcome::Terminated, $outcome);
        self::assertSame('failed', $this->contracts()->findByOrderId($result->orderId)?->getStateValue());
        $order = $this->orderRow($result->orderId);
        self::assertSame(1, (int) $order['OXSTORNO']);
        self::assertContains((string) $order['OXPAID'], ['', '0000-00-00 00:00:00']);
    }

    public function testOpen_AfterACancel_TheSameKeyReplaysTheCancelledOrder(): void
    {
        $user = $this->customer('after');
        $first = $this->open($user, 'key-after');
        $this->terminations()->cancel($first->contract, 'provider_declined');

        $again = $this->open($user, 'key-after');

        self::assertTrue($again->replayed);
        self::assertSame($first->orderId, $again->orderId);
        self::assertSame('cancelled', $again->contract->getStateValue(), 'a retry needs a new key');
    }

    #[DataProvider('invalidRequests')]
    public function testOpen_InvalidInput_WritesNoRow(string $case, string $errorCode): void
    {
        $user = $this->customer('invalid');
        $before = $this->rowCounts();

        $this->assertRefused($errorCode, fn () => $this->openInvalid($case, $user));

        self::assertSame($before, $this->rowCounts(), 'nothing was written for ' . $case);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidRequests(): array
    {
        return [
            'unknown customer' => ['unknown_customer', FreeTextOrderException::CUSTOMER_UNKNOWN],
            'unknown payment method' => ['unknown_payment', FreeTextOrderException::PAYMENT_METHOD_UNKNOWN],
            'currency not offered' => ['currency_not_allowed', FreeTextOrderException::CURRENCY_NOT_ALLOWED],
            'other shop' => ['other_shop', FreeTextOrderException::SHOP_MISMATCH],
            'zero amount' => ['zero_amount', FreeTextOrderException::AMOUNT_NOT_POSITIVE],
            'empty text' => ['empty_text', FreeTextOrderException::ITEM_TEXT_EMPTY],
            'vat out of range' => ['vat_out_of_range', FreeTextOrderException::VAT_RATE_OUT_OF_RANGE],
        ];
    }

    public function testOpen_InAnotherShopOfTheMall_WritesThatShopsIdOnOrderAndContract(): void
    {
        $this->skipUnlessTheShopHasASecondShop();
        $config = Registry::getConfig();
        $shopBefore = (int) $config->getShopId();
        $config->setShopId(2);

        try {
            $user = $this->customer('mall');
            $result = $this->open($user, 'key-mall');

            self::assertSame(2, (int) $this->orderRow($result->orderId)['OXSHOPID']);
            self::assertSame(2, $result->contract->getShopId());
            $this->assertRefused(
                FreeTextOrderException::SHOP_MISMATCH,
                fn () => $this->service()->open($this->request((string) $user->getId(), 'key-mall-1', shopId: 1))
            );
        } finally {
            $config->setShopId($shopBefore);
        }
    }

    public function testOpen_ACustomerOfAnotherShopWhenCustomersAreNotShared_IsUnknown(): void
    {
        $user = $this->customer('foreign');
        $config = Registry::getConfig();
        $mallUsers = $config->getConfigParam('blMallUsers');
        $config->setConfigParam('blMallUsers', false);
        DatabaseProvider::getDb()->execute('UPDATE oxuser SET OXSHOPID = 2 WHERE OXID = ?', [$user->getId()]);
        $before = $this->rowCounts();

        try {
            $this->assertRefused(FreeTextOrderException::CUSTOMER_UNKNOWN, fn () => $this->open($user, 'key-foreign'));
            self::assertSame($before, $this->rowCounts());
        } finally {
            $config->setConfigParam('blMallUsers', $mallUsers);
        }
    }

    /**
     * Shop 2 exists in an Enterprise Edition mall only. The Community Edition (CI) has one shop, and loading the
     * configuration of a shop that is not there fails with "Unable to load shop config values from database".
     */
    private function skipUnlessTheShopHasASecondShop(): void
    {
        $shopRows = (int) $this->doctrine->fetchOne('SELECT COUNT(*) FROM oxshops WHERE OXID = :shop', ['shop' => 2]);
        $configRows = (int) $this->doctrine->fetchOne(
            'SELECT COUNT(*) FROM oxconfig WHERE OXSHOPID = :shop',
            ['shop' => 2]
        );
        if ($shopRows === 0 || $configRows === 0) {
            self::markTestSkipped('The shop has no second shop (a mall is an Enterprise Edition feature).');
        }
    }

    private function open(
        User $user,
        string $key,
        int $grossMinor = 1999,
        string $text = "Consulting for <b>December</b>\n"
    ): FreeTextOrderResult {
        return $this->service()->open($this->request($user->getId() ?? '', $key, $grossMinor, $text));
    }

    private function request(
        string $userId,
        string $key,
        int $grossMinor = 1999,
        string $text = "Consulting for <b>December</b>\n",
        string $paymentId = self::PAYMENT_ID,
        string $currency = 'EUR',
        int $shopId = 0,
    ): FreeTextOrderRequest {
        return new FreeTextOrderRequest(
            $userId,
            $shopId > 0 ? $shopId : (int) Registry::getConfig()->getShopId(),
            $paymentId,
            new FreeTextOrderLine($text, $grossMinor, $currency, 1900),
            $key,
            'merchant_charge'
        );
    }

    private function openInvalid(string $case, User $user): FreeTextOrderResult
    {
        $userId = (string) $user->getId();
        $request = match ($case) {
            'unknown_customer' => $this->request('no-such-customer', 'k'),
            'unknown_payment' => $this->request($userId, 'k', paymentId: 'no_such_payment'),
            'currency_not_allowed' => $this->request($userId, 'k', currency: 'JPY'),
            'other_shop' => $this->request($userId, 'k', shopId: 99),
            'zero_amount' => $this->request($userId, 'k', grossMinor: 0),
            'empty_text' => $this->request($userId, 'k', text: '  <br> '),
            'vat_out_of_range' => $this->requestWithVat($userId, 6000),
            default => throw new \LogicException('unknown case ' . $case),
        };

        return $this->service()->open($request);
    }

    private function requestWithVat(string $userId, int $basisPoints): FreeTextOrderRequest
    {
        return new FreeTextOrderRequest(
            $userId,
            (int) Registry::getConfig()->getShopId(),
            self::PAYMENT_ID,
            new FreeTextOrderLine('Consulting', 1999, 'EUR', $basisPoints),
            'k',
            'merchant_charge'
        );
    }

    private function customer(string $suffix): User
    {
        $this->createFixturePayment();

        return $this->createFixtureUser('ft_' . $suffix);
    }

    private function service(): FreeTextOrderServiceInterface
    {
        /** @var FreeTextOrderServiceInterface $service */
        $service = ContainerFactory::getInstance()->getContainer()->get(FreeTextOrderServiceInterface::class);

        return $service;
    }

    private function contracts(): ContractRepositoryInterface
    {
        /** @var ContractRepositoryInterface $contracts */
        $contracts = ContainerFactory::getInstance()->getContainer()->get(ContractRepositoryInterface::class);

        return $contracts;
    }

    private function commits(): ContractCommitServiceInterface
    {
        /** @var ContractCommitServiceInterface $commits */
        $commits = ContainerFactory::getInstance()->getContainer()->get(ContractCommitServiceInterface::class);

        return $commits;
    }

    private function terminations(): ContractTerminationServiceInterface
    {
        /** @var ContractTerminationServiceInterface $terminations */
        $terminations = ContainerFactory::getInstance()->getContainer()
            ->get(ContractTerminationServiceInterface::class);

        return $terminations;
    }

    /** @return array<string, mixed> */
    private function orderRow(string $orderId): array
    {
        $row = DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC)
            ->getRow('SELECT * FROM oxorder WHERE OXID = ?', [$orderId]);
        self::assertIsArray($row);
        self::assertNotSame([], $row, 'the order row exists');

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function orderLines(string $orderId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC)
            ->getAll('SELECT * FROM oxorderarticles WHERE OXORDERID = ?', [$orderId]);

        return $rows;
    }

    /** @return array<string, int> */
    private function leftoverRows(): array
    {
        $left = [];
        foreach (self::CUSTOMER_TABLES as $table) {
            $left[$table] = (int) $this->doctrine->fetchOne(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE OXUSERID LIKE :prefix',
                ['prefix' => self::CUSTOMER_PREFIX . '%']
            );
        }
        $left['oe_payments_idempotency'] = (int) $this->doctrine->fetchOne(
            'SELECT COUNT(*) FROM oe_payments_idempotency WHERE ' . self::OWN_KEYS,
            ['since' => $this->startedAt]
        );

        return $left;
    }

    private function deleteLeftoverRows(): void
    {
        $this->doctrine->executeStatement(
            'DELETE t FROM oe_payments_transaction t JOIN oe_payments_contract c ON c.OXID = t.OXCONTRACTID'
            . ' WHERE c.OXUSERID LIKE :prefix',
            ['prefix' => self::CUSTOMER_PREFIX . '%']
        );
        $this->doctrine->executeStatement(
            'DELETE FROM oxorderarticles WHERE OXORDERID IN (SELECT OXID FROM oxorder WHERE OXUSERID LIKE :prefix)',
            ['prefix' => self::CUSTOMER_PREFIX . '%']
        );
        foreach (self::CUSTOMER_TABLES as $table) {
            $this->doctrine->executeStatement(
                'DELETE FROM ' . $table . ' WHERE OXUSERID LIKE :prefix',
                ['prefix' => self::CUSTOMER_PREFIX . '%']
            );
        }
        $this->doctrine->executeStatement(
            'DELETE FROM oe_payments_idempotency WHERE ' . self::OWN_KEYS,
            ['since' => $this->startedAt]
        );
    }

    private function contractsOf(User $user): int
    {
        return (int) $this->doctrine->fetchOne(
            'SELECT COUNT(*) FROM oe_payments_contract WHERE OXUSERID = :user',
            ['user' => $user->getId()]
        );
    }

    private function rowsWhere(string $table, string $column, string $value): int
    {
        return (int) DatabaseProvider::getDb()->getOne(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . ' = ?',
            [$value]
        );
    }

    /** @return array{int, float, float} */
    private function catalogFingerprint(): array
    {
        $row = DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_NUM)
            ->getRow('SELECT COUNT(*), COALESCE(SUM(OXSTOCK), 0), COALESCE(SUM(OXSOLDAMOUNT), 0) FROM oxarticles');

        return [(int) $row[0], (float) $row[1], (float) $row[2]];
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (self::COUNTED_TABLES as $table) {
            $counts[$table] = (int) $this->doctrine->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }

        return $counts;
    }

    private function assertRefused(string $errorCode, callable $action): void
    {
        try {
            $action();
        } catch (FreeTextOrderException $refused) {
            self::assertSame($errorCode, $refused->errorCode);

            return;
        }
        self::fail('expected a FreeTextOrderException with code ' . $errorCode);
    }
}
