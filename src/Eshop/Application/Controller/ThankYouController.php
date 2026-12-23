<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Eshop\Application\Controller;

use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\PaymentBase\Checkout\Contract\CheckoutNoticeRelocatorInterface;
use Throwable;

/**
 * A payment still settling is not an error.
 *
 * A PSP that returns the customer while the payment is still open has one
 * channel for saying so — `UtilsView::addErrorToDisplay()` — and the shop
 * paints everything in that channel as a dismissible red alert above the page.
 * The customer's order went through, and the first thing they see is red.
 *
 * This takes those messages out of the stash while the page renders, so they
 * can be shown inside the thank-you text instead. ShopControl reads the stash
 * *after* the controller has rendered, so by then there is nothing left for it
 * to paint.
 *
 * Provider-agnostic on purpose: it is the page that decides how a message on it
 * is framed, not each PSP. Any module that queues a message on its way to the
 * thank-you page gets it presented as a notice, without knowing this exists.
 *
 * @since 2026-09-01
 */
// @phpstan-ignore-next-line (ThankYouController_parent is an OXID virtual class generated at activation)
class ThankYouController extends ThankYouController_parent
{
    /** @var array<int, string>|null */
    private ?array $paymentNotices = null;

    /** OPC-171 — the product id the also-bought list is built for when the basket was rebuilt from the order. */
    private ?string $restoredFirstProductId = null;

    /**
     * {@inheritDoc}
     *
     * OPC-171 — after core has identified the order, a basket emptied by a lost session is rebuilt from it.
     *
     * The return leg accepts a provider's return on the contract token alone and writes `sess_challenge` into
     * whatever session the browser arrives with. When the shop session ended while the shopper paid (measured on
     * pay1: Stripe sheet already mounted, session expired, payment completed, order #2503 OK), that is a fresh
     * session with an empty basket — and core's render() sends a thank-you page without basket products to the
     * start page. The shopper paid and was told nothing. Rebuilding the basket from the order core loaded through
     * `sess_challenge` gives the page what it renders (the order number via the basket's order id, the
     * also-bought list from its articles). The normal path, where the session basket still holds the products,
     * is untouched. No native return type, for the reason given on render().
     *
     * @return void
     */
    public function init()
    {
        parent::init();

        try {
            $this->restoreBasketFromConfirmedOrder();
        } catch (Throwable) {
            // Core's own behaviour (the start page) beats a broken confirmation page.
        }
    }

    protected function restoreBasketFromConfirmedOrder(): void
    {
        $basket = $this->getBasket();
        if ($basket instanceof Basket && $basket->getProductsCount() > 0) {
            return;
        }

        $order = $this->getOrder();
        if (!$order || !$order->getFieldData('oxordernr')) {
            return;
        }

        $rebuilt = $this->newOrderBasket();
        foreach ($order->getOrderArticles(true) as $orderArticle) {
            // Core's addOrderArticleToBasket() DELETES a bundle order article (it serves admin recalculation,
            // which re-derives bundles). A confirmation page never deletes a row of a placed order.
            if ($orderArticle->isBundle()) {
                continue;
            }
            $rebuilt->addOrderArticleToBasket($orderArticle);
        }
        if ($rebuilt->getProductsCount() === 0) {
            return;
        }

        $rebuilt->setOrderId((string) $order->getId());
        $this->_oBasket = $rebuilt;
        $first = array_values($rebuilt->getContents())[0] ?? null;
        $this->restoredFirstProductId = $first ? (string) $first->getProductId() : '';
    }

    /**
     * {@inheritDoc}
     *
     * OPC-171 — core reads the first basket item's article here; an item rebuilt from an order article answers
     * with the OrderArticle, which has no also-bought list (measured: the template threw and the page came out
     * blank). For a rebuilt basket the real article is loaded instead; the normal path is core's.
     *
     * @return mixed
     */
    public function getAlsoBoughtTheseProducts()
    {
        if ($this->restoredFirstProductId === null) {
            return parent::getAlsoBoughtTheseProducts();
        }

        return $this->alsoBoughtFor($this->restoredFirstProductId);
    }

    /** Seam: the also-bought list of one product, false when there is none. */
    protected function alsoBoughtFor(string $productId): mixed
    {
        $article = oxNew(\OxidEsales\Eshop\Application\Model\Article::class);
        if ($productId === '' || !$article->load($productId)) {
            return false;
        }

        return $article->getCustomerAlsoBoughtThisProducts();
    }

    /** Seam: the basket the confirmed order's articles are put into. */
    protected function newOrderBasket(): Basket
    {
        return oxNew(Basket::class);
    }

    /**
     * {@inheritDoc}
     *
     * No native return type on purpose: core declares none, and the first module in the class chain to
     * declare one forces every other module extending this method to repeat it or PHP fatals
     * (payment-base issue #3). The type lives in the docblock.
     *
     * @return string
     */
    public function render()
    {
        // Before parent::render(), because taking the messages is what keeps
        // them out of the red banner, and nothing downstream needs them there.
        $this->takePaymentNotices();

        return (string) parent::render();
    }

    /**
     * Template getter — the messages queued for this page, translated, to be
     * rendered inside the thank-you text.
     *
     * @return array<int, string>
     */
    public function getPaymentNotices(): array
    {
        return $this->paymentNotices ?? [];
    }

    /**
     * Memoised: the stash is emptied by the first read, so a second call would
     * answer nothing and silently lose the notice for the template.
     */
    protected function takePaymentNotices(): void
    {
        if ($this->paymentNotices !== null) {
            return;
        }

        try {
            $this->paymentNotices = $this->getNoticeRelocator()->takeDisplayNotices();
        } catch (Throwable) {
            // A confirmation page that renders without its notice beats one
            // that does not render at all.
            $this->paymentNotices = [];
        }
    }

    protected function getNoticeRelocator(): CheckoutNoticeRelocatorInterface
    {
        /** @var CheckoutNoticeRelocatorInterface $relocator */
        $relocator = ContainerFactory::getInstance()
            ->getContainer()
            ->get(CheckoutNoticeRelocatorInterface::class);

        return $relocator;
    }
}
