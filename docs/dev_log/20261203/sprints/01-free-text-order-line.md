# Sprint 01 — An order with its payment contract from one free-text line

**Engineering requirements (binding):** [`dev_log/_engeneering_requirements.md`](../../_engeneering_requirements.md)
**Date:** 2026-12-03 · **Decision:** owner, 2026-12-03, "option B" of the PayPal spike
[`12.1-mit-spike.md`](../../../../../paypal/docs/dev_log/20261127/reports/12.1-mit-spike.md) section 3.
**Language:** ASD-STE100. **Repository:** payment-base only. Providers (paypal, stripe, mollie-payment),
one-page-checkout and the shop core: no change.
**Branch:** `b-7.4.x-free-text-order-line` from `b-7.4.x` 6d49d58. The owner merges.
**First consumer:** the PayPal merchant charge (sprint 12, story 1). **Later consumer:** subscription renewals.

## Definition of Done

1. A provider module calls one method with a customer id, a shop id, a payment method id, one item text, a gross
   amount in minor units, a currency, a VAT rate and an idempotency key. It gets back an order and a contract.
2. The order total is the typed gross amount to the cent. The order has no delivery cost, no payment cost, no voucher.
   No stock changes. No catalog article is written.
3. The order belongs to the customer and to the shop, has an order number, shows in the shop admin order list, and
   shows one line with the item text in the Payment tab.
4. The contract is a normal contract (state `pending`, the condition of a checkout contract). A provider
   settles it with the code that exists today (`setProvider` → return resolver / settler → `ContractCommitService`).
5. Invalid input is a named error before anything is written.
6. The same idempotency key twice gives the same order and the same contract. The same key with other data is refused.
7. A consumer whose payment fails ends the attempt with `ContractTerminationServiceInterface::cancel()`. The order is
   cancelled (storno). No paid order stays. A test proves it.
8. `./bin/pre-commit-check.sh --full` gives `Status: COMMITABLE`. The unit suites of paypal, stripe and
   mollie-payment give the same counts as before.

## Pre-sprint checklist (from the requirements)

| # | Question | Answer |
|---|---|---|
| 1 | Which failing test drives the first commit? | `FreeTextOrderLineTest::testConstruct_PositiveAmount_KeepsTheMinorUnits` (class does not exist: red). Then one red test for each story below. |
| 2 | Which rule is load-bearing? | *Contract-first, one path* (the order exists through the same early-order handler as every checkout), *Additive only*, *OXID totals win* (the order total is what the writer is given, no recalculation by payment-base), *Agnosticism* (no provider name in the seam). |
| 3 | What is not in scope? | A GraphQL or MCP entry point. An order confirmation mail. Delivery or payment costs. Several lines in one order. A refund of the order (the provider already has it). A schema change. The PayPal side (a separate repository, a separate branch). |
| 4 | What is deleted? | Nothing. The seam is new code on purpose: no existing path can make an order without an article. |
| 5 | Which consumers are affected? | None changes. paypal needs a twin branch later to call the seam; this sprint changes no consumer. The three suites run before and after. |
| 6 | What is the rollback? | The code is inert until a provider calls it. Rollback is to revert the merge. No migration runs, so no data step is needed. Orders already made stay valid core orders. |

## Reading: how a contract and an early order are opened today

| Need | Where it comes from today |
|---|---|
| The amount, VAT, currency of a contract | `ContractService::createContract($userId, $basket)` reads a core `Basket` into a `BasketSnapshot` (items, totals, currency). A `Basket` holds catalog articles only (`UserBasketProvider::buildBasket` → `Basket::addToBasket(articleId, …)`). |
| The order lines, delivery and payment costs, order number, payment row | Core `Order::finalizeOrder($basket, $user)`. It loads every basket line as an article (`BasketItem::getArticle()`), adds delivery and payment cost from the basket, draws the order number (`setNumber()`) and writes the payment row (`setPayment()`). |
| Where the order is made for a contract | `EarlyOrderCreationHandler` (registered by each provider on `ContractDraftCompletedEvent`) → `EarlyOrderWriterInterface::write($contract, CreateOrderRequest)` → `OxidShopOrderService::createOrder` → `finalizeOrder`. The handler claims the order creation (`OrderCreationClaim`), moves the contract `draft → not_finished → pending` and dispatches `OrderCreatedEvent`. |
| The paid mark and the ledger | After the provider confirms: `ContractCommitService` → `ContractCommittedEvent` → `OrderPaymentStateService` (OXPAID, OXTRANSSTATUS) and the capture ledger. They work on the order id and the contract. They read no basket. |
| An attempt that ends | `ContractTerminationService::cancel/fail/expire` → `OxidLinkedOrderEnding` → core `cancelOrder()` (storno, restock, voucher release). |
| Idempotency | `oe_payments_idempotency` through `IdempotencyRepositoryInterface` (`claim`, `save`, `findByKey`). |

Why no existing path fits: `finalizeOrder` needs a basket line with a catalog article. A hidden article per charge
(option A) writes the catalog and lets core add delivery and payment costs. The spike proved the failure
(`ContractTotalsException`).

## Design (the smallest additive seam)

```
Provider module                                                       payment-base (new, namespace Checkout\FreeText)
  FreeTextOrderServiceInterface::open(FreeTextOrderRequest): FreeTextOrderResult
    FreeTextOrderValidator   customer, shop, currency, payment method known   (FreeTextOrderShopQueryInterface)
    FreeTextOrderKeys        claim / complete / release on oe_payments_idempotency
    FreeTextContractFactory  DRAFT contract: snapshot with one line + metadata (line, payment id, channel)
    EarlyOrderCreationHandler (the existing class, one more instance, not tagged)
        → OxidFreeTextEarlyOrderWriter (EarlyOrderWriterInterface)
            → Order::writeFreeTextLine()  (payment-base's Order extension, core's protected methods)
```

| Class | One job |
|---|---|
| `FreeTextOrderLine` | Value object: sanitised item text, gross in minor units, currency, VAT rate in basis points. Net and VAT in integer arithmetic. |
| `FreeTextOrderRequest` | Value object: customer id, shop id, payment id, line, idempotency key, channel. |
| `FreeTextOrderResult` | Value object: contract, order id, order number, `replayed`. |
| `FreeTextOrderException` | Named errors with a stable `errorCode`. |
| `FreeTextOrderServiceInterface` / `FreeTextOrderService` | The one entry point. Validate, claim the key, open, answer; on a failure end the attempt and release the key. |
| `FreeTextOrderValidator` | The checks that need the shop. No write. |
| `FreeTextOrderKeys` | The idempotency record of a request. |
| `FreeTextContractFactory` | The draft contract of a line. Reads the line back from a contract (the writer and the replay check use it). |
| `FreeTextOrderShopQueryInterface` / `OxidFreeTextOrderShopQuery` | Port: customer, payment method and currency of the active shop. |
| `OxidFreeTextEarlyOrderWriter` | Adapter: the core order of a contract with a free-text line. |
| `Order::writeFreeTextLine()` + `FreeTextWritableOrderInterface` | The part that needs core's protected order methods. Same pattern as `RewritableOrderInterface`. |
| `CharacterClass::replaceUniversalReject()` | New, additive: the one blocklist of the validation system, used by the text sanitiser. |

### Decisions

| # | Decision | Reason |
|---|---|---|
| D1 | The seam is a service with a request value object. It does not extend `CheckoutBasketProviderInterface`. | The order service builds orders from a `Basket`; a core `Basket` cannot hold a line without an article. A new provider would change an existing interface contract. |
| D2 | The core order is written by `Order::writeFreeTextLine()` in payment-base's own `Order` extension. | The extension is the established way to reach core's protected methods (`setNumber`, `setPayment`, `assignUserInformation`). No core file changes. |
| D3 | The existing `EarlyOrderCreationHandler` class makes the early order: one more service instance, wired with the free-text writer, **not tagged** and **not dispatched**. | One lifecycle (claim, `draft → not_finished → pending`, `OrderCreatedEvent`, open attempt). Stripe registers the class on the dispatcher; a dispatched `ContractDraftCompletedEvent` would reach that registration and create the order twice. The service calls its own instance directly. |
| D4 | The contract is created by `FreeTextContractFactory`, not by `ContractService::createContract`. Its one condition is `payment_authorized`. | `createContract` reads a `Basket`. The factory uses the same snapshot item keys and the same repository. All three provider checkouts pass `conditionTypes: ['payment_authorized']`. `ContractService`'s own default also adds `fraud_check`, for which no provider registers a handler: a contract with it never reaches `ready_to_commit` (found by the settle test). |
| D5 | Amount in integer minor units. VAT rate in basis points (1900 = 19 %), range 0 to 5000. | No float in the input. Net and VAT come from integer arithmetic, rounded half up; net = gross − VAT, so the parts always add up. |
| D6 | The idempotency record is in `oe_payments_idempotency` (operation `free-text-order`). In flight it lives 5 minutes. When the order exists it lives one year. | No schema change. A crash in flight frees the key after the lease. |
| D7 | The same key with other data is refused (`idempotency_key_reused`). | A replay that returns an order for other data hides a defect of the caller. |
| D8 | The provider and the provider order id are **not** set by the seam. The consumer calls `setProvider` after its own create call, as in a checkout. | The seam does not know a provider (Agnosticism). |
| D9 | The request names the shop id. It must equal the active shop (`ShopContextInterface`). | In a mall the caller runs in the shop of the customer. A mismatch is a defect of the caller, not something to switch silently. |
| D10 | The text sanitiser is in payment-base (`CharacterClass::replaceUniversalReject`, tags removed, spaces collapsed, 255 characters at most). A longer text is refused, not cut. | paypal's `TextSanitiser` is in the paypal module and cannot be a dependency of payment-base. The consumer still cleans the text for its own wire. |
| D11 | The order has no confirmation mail. | The mail templates read the catalog article of each line. A free-text order has none. Nothing is stashed, so `OrderConfirmationMailHandler` sends nothing. The consumer sends its own receipt. |
| D12 | A failed payment ends with `ContractTerminationServiceInterface::cancel($contract, $reason)`. No new mechanism. | It stornos the unpaid order through core `cancelOrder()` and keeps the order number. It must be called before the contract is committed. |

## Stories (tests first)

### S1 — Value objects and the sanitiser
**Tests first** (`tests/Unit/Checkout/FreeText/`, `tests/Unit/Validation/CharacterClassTest.php`)
- `FreeTextOrderLineTest`: `testConstruct_PositiveAmount_KeepsTheMinorUnits`;
  `testConstruct_ZeroOrNegativeAmount_IsRefused`; `testConstruct_TextWithMarkupAndControls_IsSanitised`;
  `testConstruct_EmptyTextAfterSanitising_IsRefused`; `testConstruct_TextOver255Characters_IsRefused`;
  `testConstruct_VatRateOutOfRange_IsRefused`; `testConstruct_CurrencyNotThreeCapitals_IsRefused`;
  `testVat_GrossAndRate_GivesNetAndVatThatAddUpToTheGross` (data set: 1999 at 19 %, 1 at 19 %, 10000 at 7 %, 5 at 0 %);
  `testGrossAmount_Cents_GivesTheExactMajorUnits`; `testToArray_FromArray_RoundTrips`.
- `FreeTextOrderRequestTest`: empty customer, payment or key is refused; an over-long key is refused.
- `CharacterClassTest::testReplaceUniversalReject_*`.

### S2 — The service, the validator, the keys, the contract factory (unit, mocks)
**Tests first**
- `FreeTextOrderValidatorTest`: unknown customer, unknown payment method, currency not allowed, shop mismatch — each
  a named error and the shop query is the only collaborator touched.
- `FreeTextOrderKeysTest`: claim taken, claim refused, `orderIdOf` for in-flight and completed, release.
- `FreeTextContractFactoryTest`: one snapshot item with the line's title, gross, net, VAT; `productId` empty;
  metadata line, payment id, channel; the condition `payment_authorized`; saved once; `lineOf($contract)` reads the line back.
- `FreeTextOrderServiceTest`: `testOpen_InvalidRequest_WritesNothing`; `testOpen_NewKey_OpensOneContractAndCompletesTheKey`;
  `testOpen_SameKeyAgain_ReturnsTheSameOrderAndContract`; `testOpen_SameKeyOtherLine_IsRefused`;
  `testOpen_KeyInFlight_IsRefused`; `testOpen_HandlerFails_EndsTheContractAndReleasesTheKey`.

### S3 — The core order (integration, real database)
**Tests first** (`tests/Integration/Checkout/FreeText/`)
- `FreeTextOrderIntegrationTest`: `testOpen_WritesOneOrderWithOneLineAndTheExactTotal`;
  `testOpen_OrderBelongsToCustomerAndShopAndHasANumber`; `testOpen_NoStockNoCatalogArticleNoCosts`;
  `testOpen_ContractIsPendingWithTheConditionOfACheckoutContract`;
  `testOpen_SameKeyTwice_OneOrderOneContract`; `testOpen_ThenProviderConfirms_CommitsTheContractAndMarksTheOrderPaid` (the settle path);
  `testOpen_ThenCancel_StornosTheOrderAndLeavesNoPaidOrder`; `testOpen_InvalidInput_WritesNoRow`;
  `testOpen_PaymentTabReadsOneLineWithTheItemText`.
- Regression: `ContractOpeningService::open` for an ordinary basket still gives a pending contract and an order with an
  article line (`FreeTextRegressionTest`).

### S4 — Wiring, documentation, gate
- `services.yaml`: the service, the validator, the keys, the factory, the writer, the private handler instance.
  `FreeTextWiringTest` (unit, reads `services.yaml`) proves the handler instance is the existing class with no tag and no autoconfiguration; the existing `ContainerBootTest` resolves the public service in the shop container.
- `docs/payment-component-integration-guide.md`: section "An order from one free-text line" with a provider example.
- `CHANGELOG.md`. Report in `reports/`. `status.md`.

## Not done here

- A GraphQL, MCP or admin entry point for the seam.
- paypal's `MerchantChargeService` (it calls `FreeTextOrderServiceInterface` in its own sprint).
- A confirmation mail, delivery cost, several lines, a net-mode order.
