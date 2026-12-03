<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Eshop\Application\Model;

use OxidEsales\PaymentBase\Eshop\Application\Model\Order;
use OxidEsales\PaymentBase\Eshop\Application\Model\Order_parent;
use OxidEsales\PaymentBase\Logging\ThrowableSummary;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\PaymentBase\Repository\VoucherReleaseInterface;
use OxidEsales\PaymentBase\Service\VoucherReleaseSettingsInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

final class RecordingOrderLine
{
    public object $oxorderarticles__oxstorno;

    public function __construct(public readonly string $id, private readonly string $articleId, int $storno = 0)
    {
        $this->oxorderarticles__oxstorno = (object) ['value' => $storno];
    }

    public function getFieldData(string $field): mixed
    {
        return match ($field) {
            'oxartid' => $this->articleId,
            // the shop's Field escapes text, the unit stub keeps the raw value only
            'oxstorno' => (int) ($this->oxorderarticles__oxstorno->value ?? $this->oxorderarticles__oxstorno->rawValue),
            default => '',
        };
    }

    public function save(): bool
    {
        Order_parent::$calls[] = 'line-saved:' . $this->id;

        return true;
    }
}

final class OrderWithLines extends Order
{
    /** @param list<RecordingOrderLine> $lines */
    public function __construct(private readonly array $lines)
    {
        // No parent constructor: the model bootstrap needs a shop.
    }

    public function getOrderArticles($blExcludeCanceled = false)
    {
        return $this->lines;
    }

    protected function getVoucherRelease(): VoucherReleaseInterface
    {
        return new class implements VoucherReleaseInterface {
            public function releaseVouchers(string $orderId): int
            {
                return 0;
            }
        };
    }

    protected function getVoucherReleaseSettings(): VoucherReleaseSettingsInterface
    {
        return new class implements VoucherReleaseSettingsInterface {
            public function isReleaseOnOrderEndEnabled(): bool
            {
                return false;
            }
        };
    }

    protected function getThrowableSummary(): ThrowableSummaryInterface
    {
        return new ThrowableSummary([]);
    }
}

/**
 * A free-text line has no catalog article. Core's cancelOrder() asks each line's cancelOrderArticle(), which asks the
 * article for its stock - for an id that is "". The line is stornoed first, so core skips it (cancelOrderArticle() does
 * nothing for a line that is stornoed); lines with an article are left to core.
 */
#[CoversClass(Order::class)]
final class OrderFreeTextCancelTest extends TestCase
{
    protected function setUp(): void
    {
        Order_parent::$calls = [];
    }

    public function testCancel_LineWithoutArticle_IsStornoedAndSavedBeforeCoreCancels(): void
    {
        $line = new RecordingOrderLine('free-text', '');

        (new OrderWithLines([$line]))->cancelOrder();

        self::assertSame(1, $line->getFieldData('oxstorno'));
        self::assertSame(['line-saved:free-text', 'parent::cancelOrder'], Order_parent::$calls);
    }

    public function testCancel_LineWithAnArticle_IsLeftToCore(): void
    {
        $line = new RecordingOrderLine('catalog', 'article-1');

        (new OrderWithLines([$line]))->cancelOrder();

        self::assertSame(0, $line->getFieldData('oxstorno'));
        self::assertSame(['parent::cancelOrder'], Order_parent::$calls);
    }

    public function testCancel_MixedLines_OnlyTheOneWithoutAnArticleIsTouched(): void
    {
        $free = new RecordingOrderLine('free-text', '');
        $catalog = new RecordingOrderLine('catalog', 'article-1');

        (new OrderWithLines([$catalog, $free]))->cancelOrder();

        self::assertSame(['line-saved:free-text', 'parent::cancelOrder'], Order_parent::$calls);
        self::assertSame(0, $catalog->getFieldData('oxstorno'));
    }

    public function testCancel_LineAlreadyStornoed_IsNotSavedAgain(): void
    {
        $line = new RecordingOrderLine('free-text', '', storno: 1);

        (new OrderWithLines([$line]))->cancelOrder();

        self::assertSame(['parent::cancelOrder'], Order_parent::$calls);
    }
}
