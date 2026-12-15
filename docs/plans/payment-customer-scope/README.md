# payment-customer-scope

`oe_payments_customer` maps one provider customer id per shop user (`UK_USER`), with no provider and no notion of
where that id is valid. A provider whose customer ids depend on the merchant account or on live/test mode (or a second
provider on the same user) overwrites the row and loses the customer's saved payment methods.

This plan scopes the mapping per **(user, provider, scope)**. The provider module SUPPLIES the scope — an opaque string
naming where its customer ids are valid; payment-base STORES and USES it and never interprets it.

First consumer: stripe-wallet saved cards (plan `stripe-saved-cards` in the stripe-wallet repository, STRP-188).

Upgrade principle: additive columns with defaults, an empty-string back-fill, one unique index swap — no provider
call, no per-row loop, re-runnable. Rows written before this release stay readable as "pre-scoping" rows; a provider
adopts its own lazily, on the user's next use.

- Use cases: `use-cases/UC-01-scoped-customer-mapping.md` (6 ACs)
- Sprint: `sprints/sprint-01-scoped-customer-mapping.md`
- Test matrix: `.test-matrix.md`

## Status

Version: 1.0.0
Depends-on: []
