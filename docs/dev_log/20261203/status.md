# Status 2026-12-03 — payment-base

Branch `b-7.4.x-free-text-order-line` (from `b-7.4.x` 6d49d58). Not pushed, not merged.
Plan: [`sprints/01-free-text-order-line.md`](sprints/01-free-text-order-line.md) · Report:
[`done/sprint-01-free-text-order-line.md`](done/sprint-01-free-text-order-line.md) · Findings and open decisions:
[`reports/01-free-text-order-line-findings.md`](reports/01-free-text-order-line-findings.md)

| Story | State | What landed | Tests |
|---|---|---|---|
| S1 value objects, sanitiser | done | `FreeTextOrderLine` (integer cents, basis points, cleaned text), `FreeTextOrderRequest`, `FreeTextOrderException`, `CharacterClass::replaceUniversalReject()` | 48 unit |
| S2 service, validator, keys, contract factory | done | `FreeTextOrderService::open()`, `FreeTextOrderValidator`, `FreeTextOrderKeys` (on `oe_payments_idempotency`), `FreeTextContractFactory` | 36 unit |
| S3 the core order | done | `Order::writeFreeTextLine()`, `OxidFreeTextEarlyOrderWriter`, the cancel step for article-less lines, the delivery-address guard | 11 unit, 27 integration (real DB) |
| S4 wiring, docs, gate | done | `services.yaml`, `docs/free-text-order.md`, README, CHANGELOG; dead-code provider, PhpStan stubs | 5 unit (wiring guard, dead-code provider); gate `Status: COMMITABLE`; Unit 2265, Integration 435 (= baseline 6 errors + 1 failure) |

Consumers (paypal 1632 / 9 errors, stripe 1663 / 34 errors, mollie 935 OK) are unchanged against the branch.
Open for the owner: D-1 to D-5 and F1 to F4 in the findings report. Next: paypal's twin branch (sprint 12, story 1) calls
`FreeTextOrderServiceInterface::open()`.
