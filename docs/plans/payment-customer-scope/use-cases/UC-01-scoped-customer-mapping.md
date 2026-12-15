# UC-01: Customer mapping scoped per provider and provider scope

## Actors
- Provider module — supplies its provider id and the scope (an opaque string naming where its customer ids are valid, e.g. a merchant account plus live/test mode)
- payment-base — stores and returns the mapping (user, provider, scope) → provider customer id; never interprets provider or scope
- Merchant — updates the shop; switches modes / accounts in the provider module

## Preconditions
- `oe_payments_customer` has one row per `OXUSERID` (`UK_USER`), no provider, no scope
- Existing rows may hold provider customer ids that are still valid

## Main flow
1. Migration `Version20261214120000` adds `OXPROVIDER VARCHAR(32) NOT NULL DEFAULT ''` and `OXSCOPE VARCHAR(128) NOT NULL DEFAULT ''`, then replaces `UK_USER` with `UK_USER_PROVIDER_SCOPE (OXUSERID, OXPROVIDER, OXSCOPE)`. Existing rows keep `''`/`''` = "pre-scoping row".
2. `PaymentCustomer` carries `provider` and `scope`; a pre-scoping record can be assigned a provider and scope once.
3. `PaymentCustomerRepositoryInterface::findByUserId(string $userId, string $provider = '', string $scope = ''): ?PaymentCustomer` returns the row matching all three; without provider/scope it returns the pre-scoping row, so a caller that does not know about scopes behaves exactly as before the update.
4. `findPreScoping(string $userId): ?PaymentCustomer` returns the user's `''`/`''` row, if any — the provider decides (by asking its own API) whether to adopt it.
5. `save()` inserts or updates; inserting a second row for the same (user, provider, scope) raises `PaymentCustomerAlreadyExistsException`, so the caller can re-read the winner of a race.

## Exceptions
- Migration run twice → no-op (column/index existence guards).
- Provider or scope longer than the column → `InvalidArgumentException` before any write.
- A provider never sees another provider's row: every lookup but `findPreScoping` filters by provider.

## Acceptance Criteria
- [x] **AC-01:** Given a table with rows written before the update, When the migration runs, Then `OXPROVIDER` and `OXSCOPE` exist with `''` on every existing row, `OXPAYMENTCUSTOMERID` is unchanged, `UK_USER_PROVIDER_SCOPE` exists and `UK_USER` does not.
- [x] **AC-02:** Given the migration already ran, When it runs again, Then it changes nothing and raises nothing.
- [x] **AC-03:** Given user U has a row for (P, S1), When `findByUserId(U, P, S2)` is called, Then it returns null; saving (U, P, S2) leaves the (U, P, S1) row unchanged; `findByUserId(U, Q, S1)` returns null.
- [x] **AC-04:** Given user U has a pre-scoping row, When `findPreScoping(U)` is called, Then it returns that row; When the provider assigns (P, S) and saves, Then `findByUserId(U, P, S)` returns it and `findPreScoping(U)` returns null.
- [x] **AC-05:** Given a row for (U, P, S) exists, When a second record for (U, P, S) is saved, Then `PaymentCustomerAlreadyExistsException` is raised and the first row is unchanged.
- [x] **AC-06:** Given the changed files, When `grep -riE "stripe|paypal|mollie"` runs over them, Then it finds nothing (payment-base stays provider-agnostic); the migration makes no HTTP call and loops over no rows in PHP.

## Files to implement
- `migration/data/Version20261214120000.php` — new migration
- `src/Contract/PaymentCustomer.php` — `provider`, `scope`, one-time assignment for pre-scoping rows
- `src/Repository/PaymentCustomerRepositoryInterface.php`, `src/Repository/DoctrinePaymentCustomerRepository.php` — scoped lookup, `findPreScoping`, race exception
- `src/Repository/PaymentCustomerAlreadyExistsException.php` — new (next to the repository's other exceptions)
