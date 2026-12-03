<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Checkout\FreeText;

use OxidEsales\PaymentBase\Adapter\ShopContextInterface;
use OxidEsales\PaymentBase\Contract\BasketSnapshot;
use OxidEsales\PaymentBase\Contract\ContractCondition;
use OxidEsales\PaymentBase\Contract\PaymentContract;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;

/**
 * `ContractService::createContract()` reads a shop `Basket`, which holds catalog articles only. This makes the same
 * contract from a line: the snapshot has the keys the service writes for a basket line, the conditions are the ones
 * every provider's checkout asks for, the shop is the active one.
 *
 * The line, the payment method and the channel go into the contract metadata. That is where the order writer reads the
 * line from (the early-order handler hands it the contract and nothing else), and what the replay check compares.
 *
 * @since 1.9.0
 */
final class FreeTextContractFactory implements FreeTextContractFactoryInterface
{
    public const METADATA_LINE = 'free_text_line';

    public const METADATA_PAYMENT_ID = 'free_text_payment_id';

    private const METADATA_CHANNEL = 'channel';

    /**
     * What the checkout of each provider module asks for (`conditionTypes` of PayPal's CheckoutContextFactory, Mollie's
     * CheckoutSessionStarter, Stripe's order controller): the provider's confirmation, nothing else. ContractService's
     * own default adds a fraud check that no provider registers a handler for; such a contract could never commit.
     */
    private const CONDITION_TYPES = [ContractCondition::TYPE_PAYMENT_AUTHORIZED];

    public function __construct(
        private readonly ContractRepositoryInterface $contracts,
        private readonly ShopContextInterface $shop,
    ) {
    }

    public function create(FreeTextOrderRequest $request): PaymentContractInterface
    {
        $contract = new PaymentContract($this->shop->getShopId(), $request->userId, $this->snapshotOf($request->line));
        foreach (self::CONDITION_TYPES as $conditionType) {
            $contract->addCondition(new ContractCondition($conditionType));
        }
        $contract->setMetadata(self::METADATA_CHANNEL, $request->channel);
        $contract->setMetadata(self::METADATA_PAYMENT_ID, $request->paymentId);
        $contract->setMetadata(self::METADATA_LINE, $request->line->toArray());
        $this->contracts->save($contract);

        return $contract;
    }

    public function lineOf(PaymentContractInterface $contract): ?FreeTextOrderLine
    {
        $stored = $contract->getMetadata(self::METADATA_LINE);
        if (!is_array($stored)) {
            return null;
        }

        /** @var array<string, mixed> $stored */
        return FreeTextOrderLine::fromArray($stored);
    }

    public function matches(PaymentContractInterface $contract, FreeTextOrderRequest $request): bool
    {
        $line = $this->lineOf($contract);

        return $line !== null
            && $line->equals($request->line)
            && $contract->getUserId() === $request->userId
            && $contract->getMetadata(self::METADATA_PAYMENT_ID) === $request->paymentId;
    }

    private function snapshotOf(FreeTextOrderLine $line): BasketSnapshot
    {
        return BasketSnapshot::fromArray([
            'items' => [[
                'productId' => '',
                'title' => $line->text,
                'quantity' => 1,
                'unitPrice' => $line->grossAmount(),
                'totalPrice' => $line->grossAmount(),
                'netPrice' => $line->netAmount(),
                'vatValue' => $line->vatAmount(),
                'vat' => $line->vatPercent(),
            ]],
            'discounts' => [],
            'totalGross' => $line->grossAmount(),
            'totalNet' => $line->netAmount(),
            'totalVat' => $line->vatAmount(),
            'currency' => $line->currency,
            'capturedAt' => date('Y-m-d H:i:s'),
        ]);
    }
}
