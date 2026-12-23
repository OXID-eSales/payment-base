<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Eshop\Application\Controller;

use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\OrderArticle;
use OxidEsales\PaymentBase\Checkout\Contract\CheckoutNoticeRelocatorInterface;
use OxidEsales\PaymentBase\Eshop\Application\Controller\ThankYouController;
use PHPUnit\Framework\TestCase;

/** A basket that records the order articles it is given, as core's addOrderArticleToBasket() keeps them. */
class RecordingOrderBasket extends Basket
{
    /** @var array<int, object> */
    public array $items = [];
    public ?string $orderId = null;

    public function addOrderArticleToBasket($oOrderArticle)
    {
        $this->items[] = $oOrderArticle;

        return null;
    }

    public function getProductsCount(): int
    {
        return count($this->items);
    }

    public function setOrderId($sId)
    {
        $this->orderId = $sId;
    }

    public function getOrderId()
    {
        return $this->orderId;
    }

    public function getContents()
    {
        return array_map(static fn (object $a) => new StubBasketItem($a->productId ?? ''), $this->items);
    }
}

/** What a basket item rebuilt from an order article tells about its product. */
class StubBasketItem
{
    public function __construct(private readonly string $productId)
    {
    }

    public function getProductId(): string
    {
        return $this->productId;
    }
}

class StubOrderArticle extends OrderArticle
{
    public function __construct(private readonly bool $bundle = false, public readonly string $productId = 'art-1')
    {
    }

    public function isBundle()
    {
        return $this->bundle;
    }
}

class PlacedOrder extends Order
{
    /** @param array<int, OrderArticle> $articles */
    public function __construct(private readonly array $articles, private readonly string $number = '2503')
    {
    }

    public function getId(): ?string
    {
        return 'order-2503';
    }

    public function getFieldData(string $field): mixed
    {
        return strtolower($field) === 'oxordernr' ? $this->number : null;
    }

    public function getOrderArticles($excludeCanceled = false)
    {
        return $this->articles;
    }
}

final class OrderBasketThankYouController extends ThankYouController
{
    public ?RecordingOrderBasket $built = null;

    public function __construct(private readonly ?Order $order, ?Basket $sessionBasket)
    {
        $this->_oBasket = $sessionBasket;
    }

    public function getOrder()
    {
        return $this->order;
    }

    protected function getNoticeRelocator(): CheckoutNoticeRelocatorInterface
    {
        return new SpyNoticeRelocator();
    }

    protected function newOrderBasket(): Basket
    {
        return $this->built = new RecordingOrderBasket();
    }

    /** @var array<int, string> */
    public array $alsoBoughtAskedFor = [];

    protected function alsoBoughtFor(string $productId): mixed
    {
        $this->alsoBoughtAskedFor[] = $productId;

        return ['also-bought-of-' . $productId];
    }
}

/**
 * OPC-171 — a shopper whose shop session ended while they paid still gets their confirmation.
 *
 * Measured on pay1 (Stripe, sheet mounted, session file then deleted, payment completed): the return leg accepts
 * the return on its contract token and writes `sess_challenge` into the fresh session, but core's
 * ThankYouController::render() requires the session basket to hold products — the fresh session has none — so it
 * redirects to the start page. The order is paid (#2503 OK); the shopper is told nothing. Every provider that comes
 * back to the thank-you page (Stripe, Mollie) takes that path, which is why the page itself rebuilds the basket from
 * the order core has already identified.
 */
final class ThankYouControllerOrderBasketTest extends TestCase
{
    public function testAnEmptySessionBasketIsRebuiltFromTheConfirmedOrder(): void
    {
        $articles = [new StubOrderArticle(), new StubOrderArticle()];
        $controller = new OrderBasketThankYouController(new PlacedOrder($articles), new RecordingOrderBasket());

        $controller->init();

        $basket = $controller->getBasket();
        self::assertSame($controller->built, $basket, 'the page renders the basket rebuilt from the order');
        self::assertSame($articles, $controller->built->items);
        self::assertSame('order-2503', $basket->getOrderId(), 'getOrder() and the template find the order through it');
    }

    /**
     * Core's addOrderArticleToBasket() DELETES a bundle order article (it is meant for admin recalculation,
     * where bundles are re-derived). The confirmation page must never delete a row of a placed order.
     */
    public function testBundleArticlesAreNeverHandedToTheBasket(): void
    {
        $plain = new StubOrderArticle();
        $controller = new OrderBasketThankYouController(
            new PlacedOrder([$plain, new StubOrderArticle(bundle: true)]),
            new RecordingOrderBasket()
        );

        $controller->init();

        self::assertSame([$plain], $controller->built->items);
    }

    public function testABasketThatStillHasProductsIsKept(): void
    {
        $session = new RecordingOrderBasket();
        $session->items = [new StubOrderArticle()];
        $controller = new OrderBasketThankYouController(new PlacedOrder([new StubOrderArticle()]), $session);

        $controller->init();

        self::assertSame($session, $controller->getBasket());
        self::assertNull($controller->built, 'the normal path is untouched');
    }

    /**
     * Core asks the first basket item for its article; a rebuilt item answers with the OrderArticle, which has no
     * also-bought list — measured on pay1, the template threw and the page came out blank.
     */
    public function testTheAlsoBoughtListOfARebuiltBasketComesFromTheRealArticle(): void
    {
        $controller = new OrderBasketThankYouController(
            new PlacedOrder([new StubOrderArticle(productId: 'art-7'), new StubOrderArticle(productId: 'art-8')]),
            new RecordingOrderBasket()
        );

        $controller->init();

        self::assertSame(['also-bought-of-art-7'], $controller->getAlsoBoughtTheseProducts());
        self::assertSame(['art-7'], $controller->alsoBoughtAskedFor);
    }

    public function testTheNormalPathKeepsCoresAlsoBoughtList(): void
    {
        $session = new RecordingOrderBasket();
        $session->items = [new StubOrderArticle()];
        $controller = new OrderBasketThankYouController(new PlacedOrder([new StubOrderArticle()]), $session);

        $controller->init();

        self::assertSame('core', $controller->getAlsoBoughtTheseProducts());
        self::assertSame([], $controller->alsoBoughtAskedFor);
    }

    public function testWithoutAPlacedOrderNothingIsRebuilt(): void
    {
        $empty = new RecordingOrderBasket();
        $controller = new OrderBasketThankYouController(new PlacedOrder([new StubOrderArticle()], number: ''), $empty);

        $controller->init();

        self::assertSame($empty, $controller->getBasket(), 'no order number: core sends the visitor to the start page');
        self::assertNull($controller->built);
    }
}
