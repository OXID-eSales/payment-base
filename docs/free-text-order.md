# An order from one free-text line

A provider module can make an order with its payment contract **outside the checkout**, from one free-text line, for a
known shop customer. The first consumer is a merchant charge of a saved account (a back-office action, the buyer is not
present). The next consumer is a subscription renewal.

The order has no catalog article. The seam does not touch the catalog, the stock, the delivery cost or the payment
cost. The order total is the gross amount the caller typed, to the cent.

Sprint: [`dev_log/20261203/sprints/01-free-text-order-line.md`](dev_log/20261203/sprints/01-free-text-order-line.md).

## The one entry point

```php
namespace OxidEsales\PaymentBase\Checkout\FreeText;

interface FreeTextOrderServiceInterface
{
    /** @throws FreeTextOrderException */
    public function open(FreeTextOrderRequest $request): FreeTextOrderResult;
}
```

Container id: `OxidEsales\PaymentBase\Checkout\FreeText\FreeTextOrderServiceInterface` (public).

### The request

```php
// $chargeKey: the key of this charge in your system (for example its id in your own table). A retry of the same
// charge sends the same key.
new FreeTextOrderRequest(
    userId: $customerId,                  // a shop customer of the active shop
    shopId: 1,                            // the active shop; a mall shop that is not the active one is refused
    paymentId: 'oxidpaypal',              // the payment method of the order (it must exist; it may be inactive)
    line: new FreeTextOrderLine(
        text: 'Consulting, December',     // cleaned: controls and tags go, spaces collapse; 255 characters at most
        grossMinor: 1999,                 // integer minor units: 19.99
        currency: 'EUR',                  // a currency the shop offers
        vatRateBasisPoints: 1900,         // 19 %. 0 to 5000. No default: the caller says it.
    ),
    idempotencyKey: $chargeKey,           // your code makes it, one per charge; free text, 128 characters at most
    channel: 'merchant_charge',           // who opens the order; stored as `channel` in the contract metadata
);
```

Nothing has a default. A missing value is a refusal, not a guess.

### The result

`FreeTextOrderResult`: `contract` (a `PaymentContractInterface`), `orderId`, `orderNumber`, `replayed`.

The contract is in state **`pending`** and has its order (`NOT_FINISHED`), as the contract of a checkout has at the moment
the customer leaves for the provider. It has the one condition every provider checkout asks for, `payment_authorized`.
It has **no provider yet**: the provider module sets its own (`setProvider`) after its own create call.

### What the order holds

| Part | Value |
|---|---|
| Total (`OXTOTALORDERSUM`, `OXTOTALBRUTSUM`) | the typed gross, in major units, exact to the currency's decimals |
| Net, VAT (`OXTOTALNETSUM`, `OXARTVAT1`, `OXARTVATPRICE1`) | integer arithmetic, VAT rounded half up, net = gross − VAT |
| Costs, voucher, discount | 0 |
| Lines | one `oxorderarticles` row: the cleaned text as title, amount 1, no article id, no article number |
| Customer, shop | the customer's billing address; shipping is the billing address; `OXSHOPID` is the active shop |
| Payment | one `oxuserpayments` row of the given method |
| Number, date, folder | drawn by core (`setNumber()`), `ORDERFOLDER_NEW` |
| Stock, catalog | untouched |
| Mail | none. The mail templates read the catalog article of each line. Send your own receipt. |

## After `open()`: what the provider module does

The contract is the one a checkout would give, so the provider module uses the code it has: it creates the payment at the
provider with the contract's id as request id, sets the provider on the contract, and lets the one money path commit.

```php
final class MerchantChargeService
{
    public function __construct(
        private readonly FreeTextOrderServiceInterface $orders,
        private readonly ContractRepositoryInterface $contracts,
        private readonly ContractCommitServiceInterface $commits,
        private readonly ContractTerminationServiceInterface $terminations,
        private readonly ProviderClient $provider,
    ) {
    }

    public function charge(string $customerId, int $grossMinor, string $text, string $key): ChargeResult
    {
        try {
            $opened = $this->orders->open(new FreeTextOrderRequest(
                $customerId, 1, 'oxidpaypal',
                new FreeTextOrderLine($text, $grossMinor, 'EUR', 1900),
                $key, 'merchant_charge'
            ));
        } catch (FreeTextOrderException $refused) {
            return ChargeResult::refused($refused->errorCode);      // nothing was written
        }

        $contract = $opened->contract;
        if ($opened->replayed) {
            return $this->answerOfEarlierCall($contract);           // see "A replay" below
        }

        $payment = $this->provider->charge($contract->getAmount(), $contract->getCurrency(), requestId: $contract->getId());
        if ($payment->isDeclined()) {
            // The payment failed: end the attempt. The order is stornoed. No paid order stays.
            $this->terminations->cancel($contract, 'provider_declined');

            return ChargeResult::declined($payment->issue());
        }

        $contract->setProvider('paypal', $payment->orderId);
        $this->contracts->save($contract);
        $this->commits->commit(new PaymentConfirmation(
            (string) $contract->getId(), 'paypal', $payment->captureId, $payment->orderId,
            $contract->getAmount(), $contract->getCurrency(), source: 'merchant_charge'
        ));

        return ChargeResult::paid($opened->orderNumber);
    }
}
```

### A failed payment: `ContractTerminationServiceInterface::cancel()`

This is the existing mechanism. It moves the contract to `cancelled`, and core's `cancelOrder()` stornos the unpaid
order (the order keeps its number; no gap in the sequence). The free-text line has no article, so there is no stock to
give back; payment-base's `Order` extension stornos such a line itself before core runs.

- Call it **before** the contract is committed. After a commit the money is taken; `cancel()` is then wrong. A payment
  that the provider took but the settle step could not book is a late-money case, not a cancel.
- `fail()` ends the contract as `failed` instead; the order is stornoed the same way. Use the one your result names.
- A cancelled attempt keeps its idempotency key. A retry is a new charge: use a new key.

### A replay

`open()` with a key that has an order already gives the **same** order and contract with `replayed: true`, and creates
nothing. The contract can be in any state, so look at it before you charge again:

| Contract state on a replay | Meaning |
|---|---|
| `pending`, no provider order id | the first call died before the provider charge: you may charge now |
| `pending` with a provider order id | the first call charged and did not settle: settle, do not charge again |
| `committed` / `fulfilled` | done |
| `cancelled` / `failed` | closed: use a new key for a new try |

The same key for **other data** (customer, payment method, line) is refused: `idempotency_key_reused`. Two customers
may use the same key.

## Errors

`FreeTextOrderException::$errorCode`. All of them mean "nothing was written", except the last two.

| Code | When |
|---|---|
| `amount_not_positive`, `amount_too_large` | gross ≤ 0, or above 10^12 minor units |
| `item_text_empty`, `item_text_too_long`, `item_text_invalid` | nothing left after cleaning, more than 255 characters, not UTF-8 |
| `vat_rate_out_of_range` | below 0 or above 5000 basis points |
| `currency_invalid` | not three capitals |
| `request_incomplete`, `idempotency_key_too_long` | an empty field (the message names it), a key above 128 characters |
| `customer_unknown`, `payment_method_unknown`, `currency_not_allowed` | not known in the active shop |
| `shop_mismatch` | the request's shop is not the active shop |
| `idempotency_key_reused` | the key belongs to an order made for other data |
| `attempt_in_flight` | another request holds the key and has no order yet: try again later |
| `order_lost` | the key names an order that has no contract: a defect of the data, report it |

A failure inside the order step (a database error) ends the attempt (contract failed, order stornoed if it exists),
frees the key and reaches the caller as the original exception.

## How it works

```
FreeTextOrderService::open()
  FreeTextOrderValidator         shop checks, no write
  FreeTextOrderKeys              claim / complete / release on oe_payments_idempotency (no schema change)
  FreeTextContractFactory        DRAFT contract: snapshot with one line, metadata (line, payment id, channel)
  EarlyOrderCreationHandler      the existing class, one more instance, not tagged, called directly
    OxidFreeTextEarlyOrderWriter (an EarlyOrderWriterInterface)
      Order::writeFreeTextLine() payment-base's Order extension, with core's protected order methods
```

The early-order handler claims the order creation, moves the contract `draft → not_finished → pending` and dispatches
`OrderCreatedEvent`: one lifecycle for every order. The service calls its own instance; it does not dispatch
`ContractDraftCompletedEvent`, because the Stripe module registers the same class on the dispatcher and the order would
be made twice.

A fresh headless scope is entered for each attempt, so the "open attempt" of the caller's session is never continued
by a second charge of the same customer.

## Limits

- One line, one amount, no net mode, no delivery, no confirmation mail.
- The customer must exist in the active shop (a customer of another shop counts unless the shop shares customers,
  `blMallUsers`).
- `ContractService::createContract()` is not used: it reads a shop basket. Its default condition `fraud_check` is not
  used either; no provider registers a handler for it, and all provider checkouts ask for `payment_authorized` only.
- The order language is core's (`getOrderLanguage()`): in a back-office request it is the language of that request.
