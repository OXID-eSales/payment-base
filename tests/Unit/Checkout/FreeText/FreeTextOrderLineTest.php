<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\Unit\Checkout\FreeText;

use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderException;
use OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FreeTextOrderLine::class)]
final class FreeTextOrderLineTest extends TestCase
{
    public function testConstruct_PositiveAmount_KeepsTheMinorUnits(): void
    {
        $line = new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900);

        self::assertSame(1999, $line->grossMinor);
        self::assertSame('EUR', $line->currency);
        self::assertSame(1900, $line->vatRateBasisPoints);
        self::assertSame('Consulting', $line->text);
    }

    #[DataProvider('amountsThatAreNotPositive')]
    public function testConstruct_ZeroOrNegativeAmount_IsRefused(int $grossMinor): void
    {
        $this->assertRefused(
            FreeTextOrderException::AMOUNT_NOT_POSITIVE,
            static fn () => new FreeTextOrderLine('Consulting', $grossMinor, 'EUR', 1900)
        );
    }

    /** @return array<string, array{int}> */
    public static function amountsThatAreNotPositive(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'far below zero' => [-100000]];
    }

    public function testConstruct_AmountAboveTheCap_IsRefused(): void
    {
        $this->assertRefused(
            FreeTextOrderException::AMOUNT_TOO_LARGE,
            static fn () => new FreeTextOrderLine('Consulting', FreeTextOrderLine::MAX_GROSS_MINOR + 1, 'EUR', 1900)
        );
        self::assertSame(
            FreeTextOrderLine::MAX_GROSS_MINOR,
            (new FreeTextOrderLine('Consulting', FreeTextOrderLine::MAX_GROSS_MINOR, 'EUR', 1900))->grossMinor
        );
    }

    public function testConstruct_TextWithMarkupAndControls_IsSanitised(): void
    {
        $line = new FreeTextOrderLine("  <b>Monthly</b>\tfee \n for <script>alert(1)</script>May\x00  ", 500, 'EUR', 0);

        self::assertSame('Monthly fee for alert(1)May', $line->text);
    }

    public function testConstruct_UnicodeLettersStay(): void
    {
        $line = new FreeTextOrderLine('Beratung für Süßwaren', 500, 'EUR', 0);

        self::assertSame('Beratung für Süßwaren', $line->text);
    }

    #[DataProvider('textsThatAreEmptyAfterSanitising')]
    public function testConstruct_EmptyTextAfterSanitising_IsRefused(string $text): void
    {
        $this->assertRefused(
            FreeTextOrderException::ITEM_TEXT_EMPTY,
            static fn () => new FreeTextOrderLine($text, 500, 'EUR', 0)
        );
    }

    /** @return array<string, array{string}> */
    public static function textsThatAreEmptyAfterSanitising(): array
    {
        return [
            'empty' => [''],
            'spaces' => ['   '],
            'controls' => ["\t\n\x00"],
            'only a tag' => ['<br>'],
        ];
    }

    public function testConstruct_TextOf255Characters_IsAccepted(): void
    {
        $line = new FreeTextOrderLine(str_repeat('ä', 255), 500, 'EUR', 0);

        self::assertSame(255, mb_strlen($line->text));
    }

    public function testConstruct_TextOver255Characters_IsRefused(): void
    {
        $this->assertRefused(
            FreeTextOrderException::ITEM_TEXT_TOO_LONG,
            static fn () => new FreeTextOrderLine(str_repeat('a', 256), 500, 'EUR', 0)
        );
    }

    #[DataProvider('vatRatesOutOfRange')]
    public function testConstruct_VatRateOutOfRange_IsRefused(int $basisPoints): void
    {
        $this->assertRefused(
            FreeTextOrderException::VAT_RATE_OUT_OF_RANGE,
            static fn () => new FreeTextOrderLine('Consulting', 500, 'EUR', $basisPoints)
        );
    }

    /** @return array<string, array{int}> */
    public static function vatRatesOutOfRange(): array
    {
        return ['negative' => [-1], 'above fifty percent' => [5001], 'a hundred percent' => [10000]];
    }

    #[DataProvider('vatRatesInRange')]
    public function testConstruct_VatRateInRange_IsAccepted(int $basisPoints): void
    {
        $line = new FreeTextOrderLine('Consulting', 500, 'EUR', $basisPoints);

        self::assertSame($basisPoints, $line->vatRateBasisPoints);
    }

    /** @return array<string, array{int}> */
    public static function vatRatesInRange(): array
    {
        return ['zero' => [0], 'reduced' => [700], 'half point' => [550], 'upper bound' => [5000]];
    }

    #[DataProvider('currenciesThatAreNotIsoCodes')]
    public function testConstruct_CurrencyNotThreeCapitals_IsRefused(string $currency): void
    {
        $this->assertRefused(
            FreeTextOrderException::CURRENCY_INVALID,
            static fn () => new FreeTextOrderLine('Consulting', 500, $currency, 0)
        );
    }

    /** @return array<string, array{string}> */
    public static function currenciesThatAreNotIsoCodes(): array
    {
        return [
            'empty' => [''],
            'lower case' => ['eur'],
            'two letters' => ['EU'],
            'four letters' => ['EURO'],
            'digits' => ['E1R'],
        ];
    }

    #[DataProvider('grossAndRate')]
    public function testVat_GrossAndRate_GivesNetAndVatThatAddUpToTheGross(
        int $grossMinor,
        int $basisPoints,
        int $expectedVat,
        int $expectedNet
    ): void {
        $line = new FreeTextOrderLine('Consulting', $grossMinor, 'EUR', $basisPoints);

        self::assertSame($expectedVat, $line->vatMinor());
        self::assertSame($expectedNet, $line->netMinor());
        self::assertSame($grossMinor, $line->vatMinor() + $line->netMinor());
    }

    /** @return array<string, array{int, int, int, int}> */
    public static function grossAndRate(): array
    {
        return [
            '19.99 at 19 %' => [1999, 1900, 319, 1680],
            'one cent at 19 %' => [1, 1900, 0, 1],
            '100.00 at 7 %' => [10000, 700, 654, 9346],
            'no VAT' => [5, 0, 0, 5],
            'exact division' => [107, 700, 7, 100],
            'a half rounds up' => [3, 5000, 1, 2],
            'large amount' => [99999999, 1900, 15966386, 84033613],
        ];
    }

    public function testGrossAmount_Cents_GivesTheExactMajorUnits(): void
    {
        self::assertSame(19.99, (new FreeTextOrderLine('Consulting', 1999, 'EUR', 0))->grossAmount());
        self::assertSame(0.01, (new FreeTextOrderLine('Consulting', 1, 'EUR', 0))->grossAmount());
        self::assertSame(1000.0, (new FreeTextOrderLine('Consulting', 1000, 'JPY', 0))->grossAmount());
    }

    public function testVatPercent_BasisPoints_GivesThePercentOfTheShop(): void
    {
        self::assertSame(19.0, (new FreeTextOrderLine('Consulting', 500, 'EUR', 1900))->vatPercent());
        self::assertSame(5.5, (new FreeTextOrderLine('Consulting', 500, 'EUR', 550))->vatPercent());
    }

    public function testToArray_FromArray_RoundTrips(): void
    {
        $line = new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900);

        $copy = FreeTextOrderLine::fromArray($line->toArray());

        self::assertTrue($line->equals($copy));
        self::assertSame($line->toArray(), $copy->toArray());
    }

    public function testEquals_OtherAmount_IsFalse(): void
    {
        $line = new FreeTextOrderLine('Consulting', 1999, 'EUR', 1900);

        self::assertFalse($line->equals(new FreeTextOrderLine('Consulting', 2000, 'EUR', 1900)));
        self::assertFalse($line->equals(new FreeTextOrderLine('Other', 1999, 'EUR', 1900)));
        self::assertFalse($line->equals(new FreeTextOrderLine('Consulting', 1999, 'USD', 1900)));
        self::assertFalse($line->equals(new FreeTextOrderLine('Consulting', 1999, 'EUR', 700)));
    }

    public function testFromArray_MissingKey_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FreeTextOrderLine::fromArray(['text' => 'Consulting']);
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
