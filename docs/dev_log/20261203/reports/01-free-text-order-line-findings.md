# Sprint 01 (2026-12-03) — findings, deviations and open decisions

For the owner. Plan: [`../sprints/01-free-text-order-line.md`](../sprints/01-free-text-order-line.md). Report:
[`../done/sprint-01-free-text-order-line.md`](../done/sprint-01-free-text-order-line.md).

## Stop conditions

None fired: no schema change, no change of an existing public interface, no change in the shop core. (The `Order`
extension and its two overrides are payment-base's own, through `metadata.php` `extend`; the extension map is unchanged.)

## Deviations from the brief, for your decision

| # | What | Why | Alternative |
|---|---|---|---|
| D-1 | The dead-code gate reported the seam as unused (its caller is the PayPal module, in another repository). I named it in `tests/PhpStan/DeadCode/OxidEntryPointUsageProvider.php` (`PROVIDER_MODULE_API`: `FreeTextOrderServiceInterface::open`, the members of the result and the exception), with a unit test. **No baseline file changed.** | "No new baseline entries". The provider is code in review; the baselines only shrink. | Add the members to `dead-code-baseline-consumer-api.neon` (the repo's home for "called from another repo"), +6 entries. Remove either when the paypal twin branch merges and the detector, run with the consumers' `src/`, sees the caller. |
| D-2 | `tests/PhpStan/phpstan.neon` got the `oxNew` ignore that the root `phpstan.neon` already has. | `bin/pre-commit-check.sh` analyses the changed files with this config. It has no `oxNew` ignore, so it failed for any change of a class that calls `oxNew()`; HEAD's `Order.php` already did (line 264). Proof: the script's config on `git show HEAD:…/Order.php` gives `Function oxNew not found` for the unchanged file. CI's `composer phpstan` was green before and after. | Revert the one line and run the script's PHPStan stage by hand; the script cannot be COMMITABLE for `Order.php` otherwise. |
| D-3 | The item text is cleaned in payment-base (`CharacterClass::replaceUniversalReject()`, tags removed, spaces collapsed, 255 characters; longer is refused, not cut), not by paypal's `TextSanitiser`. | `TextSanitiser` is in the paypal module; payment-base cannot depend on it. The new method reuses the one blocklist of the validation system (`UNIVERSAL_REJECT_PATTERN`) instead of copying it. | paypal still cleans the text for its own wire (`TextSanitiser`): the two steps are idempotent. |
| D-4 | The contract has the condition `payment_authorized` only. | Every provider checkout passes `conditionTypes: ['payment_authorized']` (paypal `CheckoutContextFactory`, mollie `CheckoutSessionStarter`, stripe order controller). `ContractService`'s default list adds `fraud_check`; no provider registers a handler for it, and the settle test showed such a contract stays `pending` after a confirmation. | — |
| D-5 | Two small changes to existing `Order` extension behaviour, both inert for basket orders: `cancelOrder()` stornos article-less lines first; `getDelAddressInfo()` returns null while a free-text line is written. | Without the first, core calls stock functions for the article id `''` (PHP warnings from an `Article` that never loaded; found by the cancel test). Without the second, `assignUserInformation()` takes the delivery address that the session names, which in a back-office or cron request belongs to somebody else (red test, checked by mutation). | A new `OrderArticle` extension would need a `metadata.php` change and a module re-activation in every shop; not done. |

## Findings (not fixed here)

| # | Finding |
|---|---|
| F1 | **Integration tests leak rows from the second test of a process on.** `IntegrationTestCase` opens its transaction on a connection it builds anew for every test, but the container keeps the services (and their Doctrine connection) of the first test. A repository then writes outside the test's transaction: contracts, keys and scope rows survive the rollback, and the test cannot see them either (I saw 28 leftover contracts after my first runs and removed them by hand). `DeferredOrderMailFixture` has a workaround (`ContainerFactory::resetContainer()`, which invalidates the cache for every process). My tests use `tests/Integration/Support/FreshServiceContainer` (drops the factory instance only; the previous one is restored in tearDown) and prove after the rollback that no row is left. Other integration classes that use a repository from the container may leak the same way. |
| F2 | `ContractService::createContract()` defaults to `[payment_authorized, fraud_check]`. `ContractOpeningService::open()` (the ACP/headless path) calls it without condition types. A contract opened that way cannot reach `ready_to_commit` while no `FraudCheckHandler` is registered (none is, in any module here). Not verified for ACP end to end; worth a look. |
| F3 | `ContractTerminationService::cancel()` is allowed from `committed` (the contract state machine only refuses terminal states). A consumer must call it before the commit. The documentation says so; the code does not enforce it. |
| F4 | `OXID` integration tests take about 2 seconds each when they rebuild the container (the test base deletes the container cache file at every test); the 28 new ones add about 90 seconds to the integration suite. |

## CI failures of 0d463a5 and their corrections

The local dev shop is an Enterprise Edition mall with provider modules. CI is a Community Edition shop with one shop and
with payment-base alone. Two tests held assumptions that are true only on the dev shop. The third report was not a failure.

| # | Report in CI | Cause | Correction |
|---|---|---|---|
| C1 | Secret scan: `generic-api-key` in `docs/free-text-order.md` line 39 | The usage example had a made-up literal as `idempotencyKey`. The literal has the shape of a key. It is not a credential. | The example now takes the key from `$chargeKey`, with a comment. No allowlist entry for the working tree. The history scan finds the same line in commit `6d41a54` (the commit is pushed, so the history stays). The repository convention is a fingerprint in `.gitleaksignore` (see `d691468`, `cb5d20d`). One line was added there. The scan is not narrowed. |
| C2 | `testOpen_InAnotherShopOfTheMall_...`: `DatabaseException: Unable to load shop config values from database` | The test sets the active shop to 2. Only a mall has shop 2. | The test skips with a reason when `oxshops` or `oxconfig` has no row for shop 2. The repository had no helper or group for edition-bound tests. Other tests use `markTestSkipped` inside the test, so this does the same. |
| C3 | `testOpen_ThenProviderConfirms_...`: `{"outcome":"pending","orderId":null,"reason":null}` | `ContractCommitService::commit()` dispatches `PaymentAuthorizedEvent`. The handlers of the commit chain (`PaymentAuthorizedEventHandler`, `ContractCommitmentHandler`) live in payment-base, but each provider module tags them in its own `services.yaml`. A shop without a provider module has a dispatcher with no listener, and the chain ends with `pending`. This is the designed split, not a defect of the seam. The dev shop has three provider modules, so the test passed there. | `tests/Integration/Support/ProviderCommitChain` puts the two handlers on the dispatcher of the running container, wired as the providers wire them. The test calls it first. On a shop with the chain, the handlers run twice. The second run finds the contract committed and does nothing. The assertion is unchanged. |
| C4 | `DoctrineContractRepositoryTest::testTransactionRollback` | This is not a failure. PHPUnit lists it under "skipped" (`--display-skipped`). It is skipped on `b-7.4.x` with the same message (CI run 45837514880: "Tests: 360 ... Skipped: 1"). The two real failures (C2, C3) set the exit code 2. The test is not changed. | None. |

Proof. C3: with the listeners of the provider modules removed by reflection and no `ProviderCommitChain`, the local run
gives the exact CI message (`pending`). With `ProviderCommitChain`, it passes. C2: the skip branch ran locally with a
shop id that does not exist (`Skipped: 1`, with the reason). Only CI can show that a real Community Edition shop gives
the same result for C2 and C3. No local Community Edition shop exists.

Other tests of the new classes do not need a mall or a provider module. They create their own customer and payment
method, and they passed in CI.

## Decisions I took inside the brief (names, numbers)

- VAT rate in **basis points**, 0 to 5000; amount in **integer minor units**, 1 to 10^12; text 255 characters (the width of `OXTITLE`).
- Idempotency key: customer-scoped, 128 characters, stored as a hash in `oe_payments_idempotency` (operation `free-text-order`); in flight 5 minutes, with an order one year. A crash in flight frees the key after the lease.
- The request names the shop id and must equal the active shop (mall).
- The payment method must exist; it may be inactive. A customer of another shop counts only when the shop shares customers (`blMallUsers`).
- No confirmation mail (templates need the catalog article of each line); the consumer sends its own receipt.
- The seam does not set the provider or the provider order id.
- The order language is core's (`getOrderLanguage()`): in a back-office request, that request's language.

## TDD record

Red was observed before the code for: the sanitiser (`CharacterClass`), the line, the validator, the key store, the
contract factory, the service, the writer, the cancel step, the delivery-address guard (mutation: removing the override
turns `TakesNoDeliveryAddressThatTheSessionNames` red), the wiring guard (mutation: adding the tag turns it red). Not
observed red, because test and code were written in one step: `FreeTextOrderRequest` and the `AMOUNT_TOO_LARGE` cap.

## For the PayPal work that follows

- Container id and signature: `FreeTextOrderServiceInterface::open(FreeTextOrderRequest): FreeTextOrderResult`.
- After `open()`: `$contract->setProvider('paypal', $payPalOrderId)`, save, then the settler / `ContractCommitService`
  (the settle test in `FreeTextOrderIntegrationTest` shows the call with a provider name; a shop needs the provider module's
  handlers for the commit chain, see C3).
- A decline: `ContractTerminationServiceInterface::cancel($contract, 'provider_declined')`.
- A replay (`replayed: true`): read the contract state before charging; the table is in `docs/free-text-order.md`.
- paypal needs a twin branch that pins payment-base to `b-7.4.x-free-text-order-line` in its CI until this merges.
