# Sprint 01 — scoped customer mapping (UC-01)

Branch: `feat/payment-customer-scope` from `b-7.4.x`. Paths are relative to the payment-base repository root.
Upgrade principle: additive columns with defaults, `''` back-fill, one index swap; no provider call, no PHP loop over
rows; re-runnable.

## TASK-T01: Smoke RED — scoped lookup absent

Context:   docs/plans/payment-customer-scope/use-cases/UC-01-scoped-customer-mapping.md
           docs/plans/payment-customer-scope/architecture/architecture.puml
           tests/Unit/Repository/DoctrinePaymentCustomerRepositoryTest.php
Files:     tests/Unit/Repository/DoctrinePaymentCustomerRepositoryScopeTest.php
Depends:   —
Estimate:  human=15m | ai=3m
Done when: `phpunit -c phpunit.xml tests/Unit/Repository/DoctrinePaymentCustomerRepositoryScopeTest.php` FAILS because `findByUserId()` takes no provider/scope, `findPreScoping()` does not exist and `PaymentCustomer` has no `getProvider()`/`getScope()` (UC-01 AC-03, AC-04 RED).

## TASK-001: Migration — OXPROVIDER, OXSCOPE, UK_USER_PROVIDER_SCOPE

Context:   docs/plans/payment-customer-scope/use-cases/UC-01-scoped-customer-mapping.md
           migration/data/Version20251031140200.php
           migration/data/Version20261103130000.php
Files:     migration/data/Version20261214120000.php
Depends:   TASK-T01
Estimate:  human=1.5h | ai=15m
Done when: `vendor/bin/oe-eshop-doctrine_migration migrations:migrate oe_payments_base` runs twice without error and `SHOW INDEX FROM oe_payments_customer` lists `UK_USER_PROVIDER_SCOPE (OXUSERID, OXPROVIDER, OXSCOPE)` and no `UK_USER`; existing rows have `OXPROVIDER=''`, `OXSCOPE=''` (UC-01 AC-01, AC-02).

## TASK-002: PaymentCustomer carries provider + scope

Context:   docs/plans/payment-customer-scope/use-cases/UC-01-scoped-customer-mapping.md
           src/Contract/PaymentCustomer.php
           tests/Unit/Contract/PaymentCustomerTest.php
Files:     src/Contract/PaymentCustomer.php
           tests/Unit/Contract/PaymentCustomerTest.php
Depends:   TASK-T01
Estimate:  human=45m | ai=8m
Done when: `phpunit tests/Unit/Contract/PaymentCustomerTest.php` GREEN — constructor takes `provider` + `scope` (both may be `''` = pre-scoping), `toArray()`/`fromArray()` carry both, `assignScope(provider, scope)` works once on a pre-scoping record and refuses on a scoped one, over-long values raise `InvalidArgumentException` (UC-01 AC-04).

## TASK-003: Scoped repository API + insert race

Context:   docs/plans/payment-customer-scope/use-cases/UC-01-scoped-customer-mapping.md
           src/Repository/PaymentCustomerRepositoryInterface.php
           src/Repository/DoctrinePaymentCustomerRepository.php
Files:     src/Repository/PaymentCustomerRepositoryInterface.php
           src/Repository/DoctrinePaymentCustomerRepository.php
           src/Repository/PaymentCustomerAlreadyExistsException.php
Depends:   TASK-001, TASK-002
Estimate:  human=2h | ai=20m
Done when: `phpunit tests/Unit/Repository/DoctrinePaymentCustomerRepositoryScopeTest.php` GREEN — `findByUserId(user, provider, scope)` filters on all three, `findPreScoping(user)` returns only the `''`/`''` row, a unique violation on insert becomes `PaymentCustomerAlreadyExistsException` (UC-01 AC-03, AC-04, AC-05).

## TASK-T02: PHPUnit GREEN — unit suite

Context:   docs/plans/payment-customer-scope/.test-matrix.md
           tests/Unit/Repository/DoctrinePaymentCustomerRepositoryTest.php
Files:     tests/Unit/Repository/DoctrinePaymentCustomerRepositoryTest.php
Depends:   TASK-003
Estimate:  human=1h | ai=10m
Done when: `phpunit -c phpunit.xml --testsuite Unit` GREEN with no new failures vs the `b-7.4.x` baseline (the pre-existing repository test adapted to the new signature); `grep -riE "stripe|paypal|mollie"` over the changed files finds nothing (UC-01 AC-03..AC-06).

## TASK-T03: Integration — repository on a real DB

Context:   docs/plans/payment-customer-scope/use-cases/UC-01-scoped-customer-mapping.md
           tests/Integration/Checkout/FullDataPersistenceFlowTest.php
           tests/phpunit-integration.xml
Files:     tests/Integration/Repository/PaymentCustomerScopeIntegrationTest.php
Depends:   TASK-T02
Estimate:  human=1.5h | ai=15m
Done when: `phpunit -c tests/phpunit-integration.xml --filter PaymentCustomerScopeIntegrationTest` GREEN — two scopes and two providers of one user coexist, a duplicate (user, provider, scope) raises `PaymentCustomerAlreadyExistsException`, adopting a pre-scoping row persists (UC-01 AC-03, AC-04, AC-05).

## TASK-T04: Data/migration — populated table, re-run

Context:   docs/plans/payment-customer-scope/use-cases/UC-01-scoped-customer-mapping.md
           migration/data/Version20261103130000.php
Files:     tests/Integration/Migration/PaymentCustomerScopeMigrationTest.php
Depends:   TASK-T03
Estimate:  human=1h | ai=12m
Done when: `phpunit -c tests/phpunit-integration.xml --filter PaymentCustomerScopeMigrationTest` GREEN — rows written before the update end with `OXPROVIDER=''`, `OXSCOPE=''`, customer ids unchanged; a second `up()` is a no-op; the migration contains no HTTP client and no per-row loop (UC-01 AC-01, AC-02, AC-06).

## Execution notes (2026-12-14)

- `findByUserId()` takes `provider`/`scope` with `''` defaults (not required parameters): a consumer still on the old
  call reads and writes pre-scoping rows exactly as before the update (operator rule: lightest possible transition).
- The exception lives next to the repository's other exceptions (`src/Repository/`), not in an `Exception/` subfolder.
- `tests/PhpStan/dead-code-baseline-consumer-api.neon`: `findPreScoping` (interface + Doctrine), `assignScope`,
  `isPreScoping` baselined as consumer API (first consumer: stripe-wallet `stripe-saved-cards`).
- Local environment limits: the shop runs DBAL 2.13 and another OXID core than the module CI, so the full unit suite
  fatals in an unrelated test and six `*ClaimTest` cases error identically on `b-7.4.x`; the touched directories were
  compared against that baseline instead. The dead-code gate cannot run locally (bootstrap stubs clash with the shop
  core) — the baseline entries are by analysis.

## Sprint estimate summary

| Bucket          | Human  | AI    |
|-----------------|--------|-------|
| Implementation  | 4.25h  | 0.72h |
| Tests           | 3.75h  | 0.67h |
| **Total**       | **8h** | **1.38h** |
| Speedup (human ÷ ai) | — | **5.8×** |

## Weryfikacja sprintu

Inside the php container (`docker compose exec -T php sh -lc 'cd /var/www/extensions/payment-base && …'`):

```bash
/var/www/vendor/bin/phpunit -c phpunit.xml --bootstrap /var/www/vendor/autoload.php --testsuite Unit      # PHPUnit (2 autoload-dev errors in Webhook/Guard are baseline)
/var/www/vendor/bin/phpunit -c tests/phpunit-integration.xml --filter 'PaymentCustomerScope'                # Integration + Data/migration
/var/www/vendor/bin/oe-eshop-doctrine_migration migrations:migrate oe_payments_base                        # run twice
composer phpstan && composer phpcs
```

Release step (operator-approved only): tag payment-base — consumers (stripe-wallet `stripe-saved-cards`) bump their pin to it.

**Sprint done when:** all listed commands GREEN.
