<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use InvalidArgumentException;
use OxidEsales\PaymentBase\Math\Money\MinorUnitConverter;
use OxidEsales\PaymentBase\Validation\CharacterClass;

/**
 * The one line of an order that has no catalog article: what the merchant typed.
 *
 * Money enters as integer minor units and the VAT rate as basis points, so no float is in the input. The item text is
 * cleaned here, once: blocked code points become a space, tags go, white space collapses. A text that is empty after
 * that, or longer than the order line column, is refused - never cut.
 *
 * Net and VAT come from integer arithmetic. VAT is rounded half up and net is gross minus VAT, so the parts always add
 * up to the gross the merchant typed.
 *
 * @since 1.9.0
 */
final readonly class FreeTextOrderLine
{
    /** The width of `oxorderarticles.OXTITLE`. */
    public const MAX_TEXT_LENGTH = 255;

    /** 50 %. Higher than any rate in the EU; a bigger number is a typing error. */
    public const MAX_VAT_RATE_BASIS_POINTS = 5000;

    /**
     * 10^12 minor units (ten billion in a two-decimal currency). Far above any charge, and low enough that the
     * integer VAT arithmetic cannot overflow.
     */
    public const MAX_GROSS_MINOR = 1_000_000_000_000;

    private const BASIS_POINTS_PER_UNIT = 10000;

    public string $text;

    public function __construct(
        string $text,
        public int $grossMinor,
        public string $currency,
        public int $vatRateBasisPoints,
    ) {
        $this->text = self::cleanText($text);
        $this->refuseAmountOutOfRange();
        $this->refuseVatRateOutOfRange();
        $this->refuseCurrencyThatIsNoIsoCode();
    }

    /**
     * @param array<string, mixed> $data what {@see toArray()} gave
     */
    public static function fromArray(array $data): self
    {
        $text = $data['text'] ?? null;
        $gross = $data['grossMinor'] ?? null;
        $currency = $data['currency'] ?? null;
        $vatRate = $data['vatRateBasisPoints'] ?? null;
        if (!is_string($text) || !is_int($gross) || !is_string($currency) || !is_int($vatRate)) {
            throw new InvalidArgumentException('A free-text line needs text, grossMinor, currency, vatRateBasisPoints');
        }

        return new self($text, $gross, $currency, $vatRate);
    }

    /**
     * @return array{text: string, grossMinor: int, currency: string, vatRateBasisPoints: int}
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'grossMinor' => $this->grossMinor,
            'currency' => $this->currency,
            'vatRateBasisPoints' => $this->vatRateBasisPoints,
        ];
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /** The gross as the shop stores it: major units, exact to the currency's decimals. */
    public function grossAmount(): float
    {
        return MinorUnitConverter::toMajorUnits($this->grossMinor, $this->currency);
    }

    public function netAmount(): float
    {
        return MinorUnitConverter::toMajorUnits($this->netMinor(), $this->currency);
    }

    public function vatAmount(): float
    {
        return MinorUnitConverter::toMajorUnits($this->vatMinor(), $this->currency);
    }

    /** The rate as the shop stores it on an order line (19.0 for 19 %). */
    public function vatPercent(): float
    {
        return $this->vatRateBasisPoints / 100;
    }

    public function vatMinor(): int
    {
        $divisor = self::BASIS_POINTS_PER_UNIT + $this->vatRateBasisPoints;

        return intdiv($this->grossMinor * $this->vatRateBasisPoints * 2 + $divisor, $divisor * 2);
    }

    public function netMinor(): int
    {
        return $this->grossMinor - $this->vatMinor();
    }

    private static function cleanText(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new FreeTextOrderException(
                FreeTextOrderException::ITEM_TEXT_INVALID,
                'The item text is not valid UTF-8'
            );
        }

        $withoutControls = CharacterClass::replaceUniversalReject($text, ' ');
        $withoutTags = strip_tags($withoutControls);
        $collapsed = preg_replace('/\s+/u', ' ', $withoutTags) ?? '';
        $clean = trim($collapsed);

        return self::refuseUnusableText($clean);
    }

    private static function refuseUnusableText(string $clean): string
    {
        if ($clean === '') {
            throw new FreeTextOrderException(FreeTextOrderException::ITEM_TEXT_EMPTY, 'The item text is empty');
        }
        if (mb_strlen($clean) > self::MAX_TEXT_LENGTH) {
            throw new FreeTextOrderException(
                FreeTextOrderException::ITEM_TEXT_TOO_LONG,
                sprintf('The item text is longer than %d characters', self::MAX_TEXT_LENGTH)
            );
        }

        return $clean;
    }

    private function refuseAmountOutOfRange(): void
    {
        if ($this->grossMinor <= 0) {
            throw new FreeTextOrderException(
                FreeTextOrderException::AMOUNT_NOT_POSITIVE,
                'The gross amount must be above zero'
            );
        }
        if ($this->grossMinor > self::MAX_GROSS_MINOR) {
            throw new FreeTextOrderException(FreeTextOrderException::AMOUNT_TOO_LARGE, 'The gross amount is too large');
        }
    }

    private function refuseVatRateOutOfRange(): void
    {
        if ($this->vatRateBasisPoints >= 0 && $this->vatRateBasisPoints <= self::MAX_VAT_RATE_BASIS_POINTS) {
            return;
        }

        throw new FreeTextOrderException(
            FreeTextOrderException::VAT_RATE_OUT_OF_RANGE,
            sprintf('The VAT rate must be between 0 and %d basis points', self::MAX_VAT_RATE_BASIS_POINTS)
        );
    }

    private function refuseCurrencyThatIsNoIsoCode(): void
    {
        if (preg_match('/^[A-Z]{3}$/', $this->currency) === 1) {
            return;
        }

        throw new FreeTextOrderException(
            FreeTextOrderException::CURRENCY_INVALID,
            'The currency must be an ISO 4217 code in capitals'
        );
    }
}
