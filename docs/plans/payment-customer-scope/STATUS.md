# STATUS: payment-customer-scope

| Task | Name | Status | Notes |
|------|------|--------|-------|
| TASK-T01 | Smoke RED — scoped lookup absent | DONE | RED confirmed before implementation |
| TASK-001 | Migration Version20261214120000 | DONE | run twice on a populated table; re-run plans nothing |
| TASK-002 | PaymentCustomer carries provider + scope | DONE | 19/19 |
| TASK-003 | Scoped repository API + insert race | DONE | provider/scope default '' (backward compatible) |
| TASK-T02 | PHPUnit GREEN | DONE | Repository 70 (6 baseline DBAL-2 errors) + Contract 223 OK |
| TASK-T03 | Integration — repository on a real DB | DONE | 3/3 |
| TASK-T04 | Data/migration — populated table, re-run | DONE | 3/3 |
