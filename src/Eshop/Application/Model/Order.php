<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Eshop\Application\Model;

use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\OrderArticle;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Email as ShopEmail;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Model\ListModel;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\PaymentBase\Adapter\FreeTextWritableOrderInterface;
use OxidEsales\PaymentBase\Adapter\RewritableOrderInterface;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\PaymentBase\Mail\DeferredOrderMail;
use OxidEsales\PaymentBase\Mail\DefersConfirmationMailInterface;
use OxidEsales\PaymentBase\Mail\OrderMailCaptureInterface;
use OxidEsales\PaymentBase\Repository\ContractOrderMailStoreInterface;
use OxidEsales\PaymentBase\Repository\VoucherReleaseInterface;
use OxidEsales\PaymentBase\Service\VoucherReleaseSettingsInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Sprint 09 — an order that ends returns its vouchers to the pool.
 *
 * A coupon is stamped as spent when the order is created. Core never lifts that
 * stamp: cancelOrder() sets oxstorno, saves and calls cancelOrderArticle() on
 * each line — so stock comes back — and delete() removes the order articles and
 * the payment row. Neither mentions vouchers. The customer's coupon is gone,
 * for an order that was called off or no longer exists.
 *
 * Delete is the worse case. The link is `oxvouchers.OXORDERID`, and every
 * release path looks a voucher up BY its order, so once the order row is gone
 * the voucher is an orphan no action can heal — not by hand, not by the
 * cleanup command. Hence the ordering below.
 *
 * This class only decides WHEN. The reset itself lives once, in
 * {@see VoucherReleaseInterface}, which is also what the cleanup command and
 * the checkout-retry cleanup call.
 *
 * STRP-176 — the order mail of a PSP checkout waits for the payment. Early
 * order creation runs finalizeOrder() before the customer pays at the PSP, and
 * core ends finalizeOrder() by mailing "thank you for your order". When the
 * order is deferred, core still renders both mails, on a capturing mailer, and
 * this object keeps them until the order creation hands them to the contract
 * (it knows the contract, the order does not). Mails waiting on a contract go
 * when the order is deleted or cancelled.
 *
 * @since 2026-09-03
 */
class Order extends Order_parent implements
    DefersConfirmationMailInterface,
    RewritableOrderInterface,
    FreeTextWritableOrderInterface
{
    private const STATUS_NOT_FINISHED = 'NOT_FINISHED';

    private const FOLDER_NEW = 'ORDERFOLDER_NEW';

    /** What a basket order carries on top of its lines and a free-text order does not. */
    private const FREE_TEXT_ZERO_COLUMNS = [
        'oxdelcost', 'oxpaycost', 'oxwrapcost', 'oxgiftcardcost', 'oxvoucherdiscount', 'oxdiscount',
    ];

    private bool $confirmationMailDeferred = false;

    /** True only while writeFreeTextLine() runs: see getDelAddressInfo(). */
    private bool $writingFreeTextLine = false;

    /** @var list<DeferredOrderMail> */
    private array $deferredMails = [];

    /**
     * Called by the early order creation of payment-base, before finalizeOrder().
     * Lives on this object only: nothing else that finalizes an order changes.
     */
    /**
     * OPC-175 — the same order, written again from the current basket.
     *
     * Core's recalculate mode (finalizeOrder(..., true)) keeps the id and the
     * order number and writes payment, totals and lines from the basket. It
     * treats every basket line as a new order line, so the old lines go first:
     * OrderArticle::delete() gives their stock back, the new lines take it
     * again on save. The recalculate mode marks no vouchers and sends no mail;
     * both are done here: the order's vouchers are released and the basket's
     * marked, and the mails are rendered on the capturing mailer (STRP-176).
     */
    public function rewriteFromBasket(Basket $basket, User $user): int
    {
        foreach ($this->getOrderArticles() as $orderArticle) {
            $orderArticle->delete();
        }
        $this->getVoucherRelease()->releaseVouchers((string) $this->getId());

        $orderState = $this->finalizeOrder($basket, $user, true);
        if ($orderState !== self::ORDER_STATE_OK) {
            return $orderState;
        }

        $this->markVouchers($basket, $user);
        $this->setOrderStatus('NOT_FINISHED');
        $this->updateOrderDate();

        $this->deferConfirmationMail();
        // getPaymentType() caches the payment the order had before the
        // rewrite; the mail must name the new one.
        $this->_oPaymentType = null;

        return $this->sendOrderByEmail($user, $basket, $this->getPaymentType());
    }

    /**
     * Sprint 01 (2026-12-03) — an order from one free-text line, with no basket.
     *
     * Core's finalizeOrder() needs a basket line with a catalog article, and adds the delivery and payment costs of
     * the basket. This writes what finalizeOrder() writes for a basket of one line, in the same order and with the
     * same core methods (user, totals, payment row, folder, order number, order date), and nothing else: no costs,
     * no voucher, no stock, no wish list, no mail. The order line has no article id.
     *
     * The order stays `NOT_FINISHED`; the contract's commit finishes it like any early order.
     *
     * @throws RuntimeException when core refuses a write or the currency is not the shop's
     */
    public function writeFreeTextLine(User $user, FreeTextOrderLine $line, string $paymentId): void
    {
        $this->writingFreeTextLine = true;
        try {
            $this->setId();
            $this->assignUserInformation($user);
            $this->assignFreeTextTotals($line);
            $this->setPayment($paymentId);
            $this->oxorder__oxfolder = new Field(self::FOLDER_NEW, Field::T_RAW);
            $this->oxorder__oxtransstatus = new Field(self::STATUS_NOT_FINISHED, Field::T_RAW);
            $this->setOrderArticleList($this->freeTextArticleList($line));
            $this->saveFreeTextOrder();
        } finally {
            $this->writingFreeTextLine = false;
        }
    }

    /**
     * Core's signature, untyped, for the chain reason cancelOrder() gives.
     *
     * assignUserInformation() reads the delivery address from the request or the SESSION (`deladrid`). A free-text
     * order is written outside the customer's session, in a back-office or cron request, so whatever address that
     * session names belongs to somebody else. While a free-text line is written there is no such address; the
     * shipping address is then the billing address (OrderShippingAddressCopier). Every other order is untouched.
     *
     * @return object|null the delivery address model of core, or null
     */
    public function getDelAddressInfo()
    {
        if ($this->writingFreeTextLine) {
            return null;
        }

        return parent::getDelAddressInfo();
    }

    public function deferConfirmationMail(): void
    {
        $this->confirmationMailDeferred = true;
    }

    /**
     * The mails the last deferred finalizeOrder() rendered, once.
     *
     * @return list<DeferredOrderMail>
     */
    public function takeDeferredMails(): array
    {
        $mails = $this->deferredMails;
        $this->deferredMails = [];

        return $mails;
    }

    /**
     * @param string|null $sOxId
     *
     * @return bool
     */
    public function delete($sOxId = null)
    {
        // BEFORE the row goes: afterwards the voucher points at an order that
        // is not in oxorder any more and can never be matched again.
        $this->releaseVouchersOfThisOrder($sOxId);

        $deleted = (bool) parent::delete($sOxId);
        if ($deleted) {
            $this->dropDeferredOrderMails($sOxId);
        }

        return $deleted;
    }

    /**
     * Deliberately without a native return type, because the shop's own
     * `Order::cancelOrder()` declares none.
     *
     * A module extension sits in a chain, not on top of the core alone: every
     * other module extending the same method becomes this class's parent or
     * child depending on activation order. PHP allows a child to ADD a return
     * type where the parent declares none, but not to replace one — so the
     * first extension in the chain that writes a type takes that freedom away
     * from everyone below it, and the shop fatals at compile time with
     * "Declaration of … must be compatible with …". Measured against
     * opal/opalsubscription, which declares `mixed` here: with both modules
     * active the storefront checkout went blank.
     *
     * Keeping the core's shape is therefore not a style choice but the only
     * signature that leaves the chain usable. The `@return` below is what tells
     * static analysis what comes back — `mixed` rather than `void` for the same
     * reason: it is what the untyped core resolves to, and it commits nobody.
     *
     * @return mixed whatever the shop returns, which today is nothing
     */
    public function cancelOrder()
    {
        $this->stornoLinesWithoutArticle();
        parent::cancelOrder();

        // After, and only after: core restocks the articles only when its own
        // save() succeeded, and the coupon follows that same signal rather than
        // inventing a second notion of "the storno took".
        $this->releaseVouchersOfThisOrder();

        // A cancelled order is never confirmed; its mail must not go out later.
        $this->dropDeferredOrderMails();
    }

    /**
     * Core's signature, untyped, for the chain reason cancelOrder() gives.
     *
     * @param mixed $oUser
     * @param mixed $oBasket
     * @param mixed $oPayment
     *
     * @return int
     */
    protected function sendOrderByEmail($oUser = null, $oBasket = null, $oPayment = null)
    {
        if (!$this->confirmationMailDeferred) {
            return parent::sendOrderByEmail($oUser, $oBasket, $oPayment);
        }

        $mailer = $this->newOrderMailer();
        if ($mailer === null) {
            // Without the Email extension nothing can keep the mail, and nothing
            // would send it later: an early mail beats none.
            $this->getOrderMailLogger()->warning(
                '[STRP-176] Email extension missing from the chain, order mail sent at order creation',
                ['orderId' => (string) $this->getId()]
            );

            return parent::sendOrderByEmail($oUser, $oBasket, $oPayment);
        }

        return $this->keepOrderMails($mailer, $oUser, $oBasket, $oPayment);
    }

    /**
     * What core's sendOrderByEmail() does - the three assignments the mail
     * templates read, then the customer and the owner mail - but on a mailer
     * that keeps the mails. Repeated rather than reused because core creates
     * its Email inside the method and offers no way to hand it another.
     *
     * Always ORDER_STATE_OK: the order creation refuses every other state, and
     * a mail the customer only gets after paying must not stop them from paying.
     * A mail that cannot be built is logged instead.
     */
    private function keepOrderMails(OrderMailCaptureInterface $mailer, mixed $user, mixed $basket, mixed $payment): int
    {
        $this->_oUser = $user;
        $this->_oBasket = $basket;
        $this->_oPayment = $payment;

        $mailer->captureAs(DeferredOrderMail::KIND_CUSTOMER);
        if (!$mailer->sendOrderEmailToUser($this)) {
            $this->logOrderMailGap('the customer order mail could not be built');
        }
        $mailer->captureAs(DeferredOrderMail::KIND_OWNER);
        $mailer->sendOrderEmailToOwner($this);
        $this->deferredMails = $mailer->takeCapturedMails();

        return self::ORDER_STATE_OK;
    }

    private function logOrderMailGap(string $what): void
    {
        $this->getOrderMailLogger()->error('[STRP-176] ' . $what . ', it will not be sent', [
            'orderId' => (string) $this->getId(),
        ]);
    }

    /**
     * Best-effort, like the voucher release: a stale row is a cleanup job, a
     * failing delete or storno is an outage.
     */
    private function dropDeferredOrderMails(?string $orderId = null): void
    {
        $id = $orderId ?? (string) $this->getId();
        if ($id === '') {
            return;
        }

        try {
            $this->getContractOrderMails()->dropByOrderId($id);
        } catch (Throwable $e) {
            $this->getOrderMailLogger()->error('[STRP-176] waiting order mails of an ended order not dropped', [
                'orderId' => $id,
                'throwable' => $this->getThrowableSummary()->fromThrowable($e),
            ]);
        }
    }

    /**
     * The end of the Email chain; null when this module's extension is not in
     * it (module chain not regenerated after activation).
     */
    protected function newOrderMailer(): ?OrderMailCaptureInterface
    {
        $mailer = oxNew(ShopEmail::class);

        return $mailer instanceof OrderMailCaptureInterface ? $mailer : null;
    }

    protected function getContractOrderMails(): ContractOrderMailStoreInterface
    {
        /** @var ContractOrderMailStoreInterface $mails */
        $mails = ContainerFactory::getInstance()
            ->getContainer()
            ->get(ContractOrderMailStoreInterface::class);

        return $mails;
    }

    protected function getThrowableSummary(): ThrowableSummaryInterface
    {
        /** @var ThrowableSummaryInterface $summary */
        $summary = ContainerFactory::getInstance()
            ->getContainer()
            ->get(ThrowableSummaryInterface::class);

        return $summary;
    }

    protected function getOrderMailLogger(): LoggerInterface
    {
        return Registry::getLogger();
    }

    /**
     * Best-effort by design. A coupon that failed to come back is a support
     * ticket; an admin action that throws is an outage.
     */
    private function releaseVouchersOfThisOrder(?string $orderId = null): void
    {
        try {
            if (!$this->getVoucherReleaseSettings()->isReleaseOnOrderEndEnabled()) {
                return;
            }

            $id = $orderId ?? (string) $this->getId();
            if ($id === '') {
                return;
            }

            $this->getVoucherRelease()->releaseVouchers($id);
        } catch (Throwable) {
            // Intentionally swallowed — see the note above. The repository
            // logs the SQL failure itself.
        }
    }

    protected function getVoucherRelease(): VoucherReleaseInterface
    {
        /** @var VoucherReleaseInterface $release */
        $release = ContainerFactory::getInstance()
            ->getContainer()
            ->get(VoucherReleaseInterface::class);

        return $release;
    }

    protected function getVoucherReleaseSettings(): VoucherReleaseSettingsInterface
    {
        /** @var VoucherReleaseSettingsInterface $settings */
        $settings = ContainerFactory::getInstance()
            ->getContainer()
            ->get(VoucherReleaseSettingsInterface::class);

        return $settings;
    }

    /**
     * A free-text line has no catalog article. Core's cancelOrder() calls cancelOrderArticle() on each line, which
     * gives stock back to "its" article - for an id that is "": PHP warnings from an Article that never loaded.
     * cancelOrderArticle() does nothing for a line that is stornoed already, so these lines are stornoed here, without
     * stock (the line is not a "new order item"). Lines with an article are left to core.
     */
    private function stornoLinesWithoutArticle(): void
    {
        foreach ($this->getOrderArticles() as $orderArticle) {
            $hasArticle = (string) $orderArticle->getFieldData('oxartid') !== '';
            if ($hasArticle || (int) $orderArticle->getFieldData('oxstorno') === 1) {
                continue;
            }
            $orderArticle->oxorderarticles__oxstorno = new Field(1);
            $orderArticle->save();
        }
    }

    private function assignFreeTextTotals(FreeTextOrderLine $line): void
    {
        $this->oxorder__oxisnettomode = new Field(0, Field::T_RAW);
        $this->oxorder__oxtotalnetsum = new Field($line->netAmount(), Field::T_RAW);
        $this->oxorder__oxtotalbrutsum = new Field($line->grossAmount(), Field::T_RAW);
        $this->oxorder__oxtotalordersum = new Field($line->grossAmount(), Field::T_RAW);
        $this->resetVats();
        $this->oxorder__oxartvat1 = new Field($line->vatPercent(), Field::T_RAW);
        $this->oxorder__oxartvatprice1 = new Field($line->vatAmount(), Field::T_RAW);
        foreach (self::FREE_TEXT_ZERO_COLUMNS as $column) {
            $this->{'oxorder__' . $column} = new Field(0, Field::T_RAW);
        }
        $this->assignFreeTextCurrency($line->currency);
        $this->oxorder__oxlang = new Field($this->getOrderLanguage());
    }

    private function assignFreeTextCurrency(string $currencyName): void
    {
        $currency = Registry::getConfig()->getCurrencyObject($currencyName);
        if (!is_object($currency)) {
            throw new RuntimeException(sprintf('The shop has no currency %s', $currencyName));
        }

        $this->oxorder__oxcurrency = new Field($currency->name);
        $this->oxorder__oxcurrate = new Field($currency->rate, Field::T_RAW);
    }

    /**
     * The one order line. Written as a new row, but not as a "new order item": that flag is what makes
     * OrderArticle::save() take stock and read the catalog article.
     */
    private function freeTextArticleList(FreeTextOrderLine $line): ListModel
    {
        /** @var OrderArticle $orderArticle */
        $orderArticle = oxNew(OrderArticle::class);
        $orderArticle->setId();
        $orderArticle->oxorderarticles__oxorderid = new Field($this->getId());
        $orderArticle->oxorderarticles__oxartid = new Field('', Field::T_RAW);
        $orderArticle->oxorderarticles__oxartnum = new Field('', Field::T_RAW);
        $orderArticle->oxorderarticles__oxtitle = new Field($line->text, Field::T_RAW);
        $orderArticle->oxorderarticles__oxamount = new Field(1, Field::T_RAW);
        $orderArticle->oxorderarticles__oxnetprice = new Field($line->netAmount(), Field::T_RAW);
        $orderArticle->oxorderarticles__oxvatprice = new Field($line->vatAmount(), Field::T_RAW);
        $orderArticle->oxorderarticles__oxbrutprice = new Field($line->grossAmount(), Field::T_RAW);
        $orderArticle->oxorderarticles__oxvat = new Field($line->vatPercent(), Field::T_RAW);
        $orderArticle->oxorderarticles__oxnprice = new Field($line->netAmount(), Field::T_RAW);
        $orderArticle->oxorderarticles__oxbprice = new Field($line->grossAmount(), Field::T_RAW);
        $orderArticle->oxorderarticles__oxordershopid = new Field(Registry::getConfig()->getShopId(), Field::T_RAW);

        /** @var ListModel $articles */
        $articles = oxNew(ListModel::class);
        $articles->offsetSet($orderArticle->getId(), $orderArticle);

        return $articles;
    }

    private function saveFreeTextOrder(): void
    {
        if (!$this->save() || !$this->setNumber()) {
            throw new RuntimeException('Core refused to write the order');
        }
        $this->updateOrderDate();
    }
}
