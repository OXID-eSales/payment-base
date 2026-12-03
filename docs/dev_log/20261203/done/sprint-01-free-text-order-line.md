# Sprint 01 — An order with its payment contract from one free-text line: completion report

**Plan:** [`../sprints/01-free-text-order-line.md`](../sprints/01-free-text-order-line.md) ·
**Engineering requirements (binding):** [`dev_log/_engeneering_requirements.md`](../../_engeneering_requirements.md) ·
**Findings and open decisions:** [`../reports/01-free-text-order-line-findings.md`](../reports/01-free-text-order-line-findings.md)
**Status:** DONE 2026-12-03, not pushed, not merged (owner decision). Date: 2026-12-03.

## Branch and commits

Branch `b-7.4.x-free-text-order-line` from `b-7.4.x` 6d49d58 (payment-base only; the checkout stays on this branch for
the PayPal work that follows).

| Commit | What |
|---|---|
| `6d41a54` | The seam: code, tests, wiring, docs (`docs/free-text-order.md`, README, CHANGELOG), the sprint plan |
| the commit of this report | Wiring guard test (`FreeTextWiringTest`), sprint plan text, this report, the findings report, `status.md` |

## Gate (payment-base)

`./bin/pre-commit-check.sh --full` → **`Status: COMMITABLE`**. Line by line (from the SDK root, in the PHP container):

| Gate | Command | Result |
|---|---|---|
| PSR-12 | `vendor/bin/phpcs --standard=tests/phpcs.xml --warning-severity=0 src/` (module dir) | 0 errors |
| PHPStan (level max, CI config) | `composer phpstan` | `[OK] No errors` |
| PHPStan (the script's config, changed files) | in `bin/pre-commit-check.sh` | `[OK] No errors` (needed the `oxNew` ignore, see findings F2) |
| PHPMD | `composer phpmd` | exit 0, no output; baseline file unchanged |
| Dead code | `composer dead-code` | `[OK] No errors`; no baseline file changed |
| Dead assets | `composer dead-assets` | `dead-assets: clean` |
| PHPUnit Unit | `vendor/bin/phpunit -c phpunit.xml --testsuite Unit` | **2265 tests, 5697 assertions, 11 skipped** (before: 2165, 5425, 11) |
| PHPUnit Integration (real dev shop DB) | `docker compose exec -T php php vendor/bin/phpunit -c extensions/payment-base/tests/phpunit-integration.xml` | **435 tests, 6 errors, 1 failure** (before: 407, 6 errors, 1 failure) |

The 6 errors and the 1 failure are the same tests before and after (`AdminPaymentOperationsIntegrationTest` x6,
`AdminModuleParityTest` x1: graphql-admin is not in this shop; the same list as the report of 2026-11-26). "Before" is
a run on the unchanged code (`git stash push -u -m free-text-baseline-20261203 -- <my paths>`, then `git stash pop`;
`git stash list` is empty again). `docs/dev_log/20261126/status.md` was never staged or reverted.

New code: no `else`, no method above 25 lines, no line above 120 characters in `src/` and `tests/` files I wrote, no
PHPMD suppression, no PHPStan baseline entry.

## Consumers against the branch (before = unchanged code)

The shop's `vendor/oxid-esales/payment-base` is a symlink to this checkout, so a consumer suite runs against what is on
disk.

| Consumer | Command | Before | After |
|---|---|---|---|
| paypal (unit) | SDK root: `docker compose exec -T php php vendor/bin/phpunit -c extensions/paypal/tests/phpunit-unit.xml` | 1632 tests, 9 errors | 1632 tests, 9 errors; same 9 names (`PhpStan\OxidEntryPointUsageProviderTest`) |
| mollie-payment (unit) | same, `extensions/mollie-payment/tests/phpunit-unit.xml` | 935 tests, 8 skipped, OK | 935 tests, 8 skipped, OK |
| stripe (unit, module dir) | `docker compose exec -w /var/www/extensions/stripe -T php vendor/bin/phpunit -c tests/phpunit-unit.xml` | 1663 tests, 34 errors, 2 warnings, 21 deprecations | identical; the 34 failing test names are identical (diffed) |

Stripe from the SDK root (`-c extensions/stripe/tests/phpunit-unit.xml`) stops with `Cannot redeclare Safe\mysqli_get_client_stats()`
before any test, with and without the change (stripe's own vendor tree); the module-dir run is the one that counts.
Not run: one-page-checkout, opalreturns, the consumers' shop-bound `tests/phpunit.xml` suites.

## What is proven on the real database, and what only by unit tests

Integration (`tests/Integration/Checkout/FreeText/`, 27 tests, real dev shop DB, every row rolled back; the test then
checks that no row of its customers is left in the order, payment, contract, scope and key tables):

| Requirement | Test |
|---|---|
| order row, one line, total exact to the cent, net and VAT add up | `testOpen_WritesOneOrderWithOneLineAndTheExactTotal` |
| no delivery or payment cost, no voucher | `testOpen_NoCostsNoVoucher` |
| customer, shop id, order number, address, folder, date | `testOpen_OrderBelongsToCustomerAndShopAndHasANumber` |
| mall: order and contract carry shop 2 when shop 2 is active; shop 1 request there is refused | `testOpen_InAnotherShopOfTheMall_…` |
| core loads it like any order; the Products tab list has one line with the text | `testOpen_TheOrderLoadsLikeAnyOrderInTheShopAndListsOneProduct` |
| no stock, no catalog article change, also not after a cancel | `testOpen_NoStockNoCatalogArticleChange` |
| contract `pending`, order linked, amount, currency, condition, channel, no provider | `testOpen_ContractIsPendingWithTheConditionOfACheckoutContract` |
| same key twice: one order, one contract, one line | `testOpen_SameKeyTwice_OneOrderOneContract` (+ two keys, two customers, other amount) |
| the settle path: provider confirms → contract committed, order paid, total unchanged; other amount refused | `testOpen_ThenProviderConfirms_…`, `testOpen_ProviderConfirmsAnotherAmount_…` |
| failed payment: `cancel()` → contract cancelled, order stornoed (`CANCELLED`), line stornoed, not paid | `testOpen_ThenCancel_…`; `fail()` the same; a retry with the same key replays the cancelled order |
| invalid input writes no row (7 cases, row counts compared) | `testOpen_InvalidInput_WritesNoRow` |
| customer of another shop is unknown when customers are not shared | `testOpen_ACustomerOfAnotherShopWhenCustomersAreNotShared_IsUnknown` |
| regression: an ordinary order's cancel still restocks; its selected delivery address is kept, also after a free-text order | `FreeTextRegressionTest` (3 tests) |
| security: a free-text order does not take the delivery address that the session names | `FreeTextRegressionTest::testFreeTextOrder_TakesNoDeliveryAddressThatTheSessionNames` (red without the `getDelAddressInfo()` override, checked by mutation) |

Unit only (mocks and test doubles; 100 new tests): value objects and the sanitiser, the validator, the key store
(records), the contract factory (snapshot, metadata), the service orchestration (order of calls, failure paths, key
release), the writer adapter (with a double of the order), the cancel step (with doubles of the order lines), the
dead-code provider, the `services.yaml` guard (no tag on the handler instance).

Not verified: the shop on OXID 7.1 to 7.3 and 7.5 and 7.6 (CI does it; the code uses core's protected order methods
`assignUserInformation`, `setPayment`, `setNumber`, `resetVats`, `updateOrderDate`, `getOrderLanguage` of 7.4); a
browser (the sprint adds no screen: the first click is the PayPal back-office action); CI (nothing is pushed).

## Changed files

`src/Checkout/FreeText/` (12 new classes and interfaces), `src/Adapter/{FreeTextWritableOrderInterface,
OxidFreeTextEarlyOrderWriter,OxidFreeTextOrderShopQuery}.php`, `src/Eshop/Application/Model/Order.php`,
`src/Validation/CharacterClass.php`, `services.yaml`, `tests/` (unit, integration, `Support/FreshServiceContainer`,
PhpStan stubs, rule exemption, dead-code provider, `phpstan.neon`), `docs/free-text-order.md`, `README.md`,
`CHANGELOG.md` (`[Unreleased]`), `docs/dev_log/20261203/`.

Shop operations: `bin/oe-console oe:cache:clear` several times (new services, and around the baseline run). No
`oe:module:install`, no `oe:module:reset-configurations`, no module (re)activation: `metadata.php` is unchanged. The
integration test base deletes the container cache file at each test; the shop builds it again on its next request.

## Limitations

See the plan ("Not done here") and `docs/free-text-order.md` ("Limits"): one line, no mail, no delivery cost, the
provider is set by the consumer.
