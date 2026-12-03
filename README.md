# Payment Base

**Provider-agnostic payment foundation with Smart-Contract Architecture for e-commerce platforms.**

## Overview

Payment Base is a universal, event-driven payment library that enables seamless integration of multiple payment providers (Stripe, PayPal, Unzer, Adyen, etc.) with **95% code reusability**. Built on the Smart-Contract Architecture pattern where "Place Order" creates a contract, not an order—orders are created only when conditions are fulfilled.

### Key Benefits

- **95% Reusability** - Provider-agnostic core, only ~5% provider-specific code needed
- **70% Faster Integration** - New payment providers in 35-50 hours vs 120-160 hours
- **Event-Driven** - All business logic triggered via PSR-14 domain events
- **Smart Contracts** - Two-step authorization with condition-based fulfillment
- **Type-Safe** - PHP 8.2+ with strict typing and PHPStan level 6 compliance

## Installation

```bash
composer require oxid-esales/payment-base
```

## Migrations

The module ships its migrations in `migration/` and registers them through
`migration/migrations.yml`. They are run by the shop's standard migration flow, which picks up
every module suite:

```bash
vendor/bin/oe-eshop-db_migrate migrations:migrate
```

`oxid-esales/oxideshop-doctrine-migration-wrapper` provides that command and is part of the
OXID eShop installation, so it does not have to be required separately.

### Run them on every `composer install` / `composer update`

The module ships `vendor/bin/oe-payment-base-migrate`, which runs only this module's suite
(`oe_payment_base`). Composer runs scripts of the project's own `composer.json` only, never those of
a dependency, so add it there:

```json
"scripts": {
    "post-install-cmd": ["oe-payment-base-migrate"],
    "post-update-cmd": ["oe-payment-base-migrate"]
}
```

Keep any commands that are already listed (append to the arrays). The command skips itself while
the shop is not set up yet (no migration wrapper, or `source/config.inc.php` still holds the
`<dbHost>` placeholder), so a first `composer install` works. Once the shop is set up, a failing
migration fails the composer run. The module must be installed (`oe:module:install`); it does not
have to be active.

## Housekeeping and rate limits

- **`oe_payments_idempotency` cleans itself.** Every insert into the table deletes up to 500 expired rows, so it stays
  at about its live size without cron. `IdempotencyRepositoryInterface::deleteExpired()` (stripe:
  `bin/oe-console stripe:prune-idempotency`) clears a backlog at once by hand.
- **Validation endpoint rate limit:** `iValidationApiRatePerMinute` requests per visitor address and minute (default 30).
  Unknown plugin ids and plugins without `src/Resources/validation-rules.php` are refused (422) before they are counted.
- **Behind a reverse proxy or CDN** set `sPaymentBaseTrustedProxies` and `sPaymentBaseClientIpHeader` (group
  "Webhooks"), or all visitors share the proxy's address, and with it one bucket of the validation and webhook limits.

## Requirements

- OXID eShop 7.4 or 7.5
- PHP 8.2+
- PSR-3 Logger (psr/log ^1.0 || ^2.0 || ^3.0)
- Doctrine DBAL ^2.13 || ^3.0
- Doctrine Migrations ^3.0
- Symfony Console and Filesystem ^6.4 || ^7.0

## Smart-Contract Architecture

Traditional payment flow creates orders immediately, then handles payment failures with complex rollback logic. The Smart-Contract pattern reverses this:

```
Traditional:  User clicks "Order" → Order created → Payment → Update order on failure
Smart-Contract: User clicks "Order" → Contract created → Conditions resolved → Order created
```

### Contract Lifecycle

```
DRAFT → PENDING → READY_TO_COMMIT → COMMITTED → FULFILLED
                                  ↘ CANCELLED / EXPIRED / FAILED
```

**States:**
- `DRAFT` - Contract initialized, basket captured
- `PENDING` - Awaiting conditions (payment auth, fraud check, stock)
- `READY_TO_COMMIT` - All conditions fulfilled
- `COMMITTED` - Order created in shop system
- `FULFILLED` - Payment captured, process complete

### Contract Conditions

Contracts track multiple conditions that must be satisfied:

```php
$contract->addCondition(new ContractCondition('payment_authorized'));
$contract->addCondition(new ContractCondition('fraud_check_passed'));
$contract->addCondition(new ContractCondition('stock_reserved'));

// Conditions fulfilled asynchronously via webhooks/events
$contract->fulfillCondition('payment_authorized');
```

## Architecture

```
┌─────────────────────────────────────────────────────────────┐
│  CONTROLLER LAYER - Thin controllers, emit events only      │
└────────────────────────────┬────────────────────────────────┘
                             │ emits
┌────────────────────────────▼────────────────────────────────┐
│  EVENT SYSTEM - Domain Events (PSR-14 compatible)           │
└────────────────────────────┬────────────────────────────────┘
                             │ triggers
┌────────────────────────────▼────────────────────────────────┐
│  SERVICE LAYER - ContractService, PaymentService            │
└────────────────────────────┬────────────────────────────────┘
                             │ uses
┌────────────────────────────▼────────────────────────────────┐
│  ADAPTER LAYER - PaymentHandlerInterface, ShopAdapterInterface│
└────────────────────────────┬────────────────────────────────┘
                             │ persists
┌────────────────────────────▼────────────────────────────────┐
│  REPOSITORY LAYER - ContractRepository, TransactionRepository│
└─────────────────────────────────────────────────────────────┘
```

## Directory Structure

```
src/
├── Adapter/            # Payment provider abstraction
│   ├── PaymentHandlerInterface.php
│   ├── Dto/            # Data transfer objects
│   └── Response/       # Standardized adapter responses
├── Contract/           # Smart-contract domain
│   ├── PaymentContract.php        # Aggregate root
│   ├── ContractCondition.php      # Condition entity
│   └── BasketSnapshot.php         # Immutable basket value object
├── Controller/         # Base controllers
│   └── Webhook/        # Webhook handling base classes
├── EventSystem/        # Event-driven architecture
│   ├── Event/          # Domain events
│   │   ├── Contract/   # Contract lifecycle events
│   │   └── Payment/    # Payment lifecycle events
│   ├── EventDispatcher.php
│   └── EventListenerProvider.php
├── GraphQL/            # Headless API glue for graphql-base/-storefront (Sprint 15): namespace mapper,
│                       #   PAYMENT_CHECKOUT right, shared Checkout*Result types, placeOrder guard
├── Checkout/Headless/  # Provider-agnostic headless checkout: start / return / cancel on the
│                       #   providers' tagged payment handlers and return resolvers
├── Middleware/         # Request/response middleware
├── Model/              # Domain models
├── Order/              # Order integration
├── Repository/         # Data access layer
├── Service/            # Business logic services
│   ├── ContractService.php
│   ├── CheckoutOrchestrator.php
│   └── Idempotency/    # Duplicate payment prevention
├── Traits/             # Reusable traits
├── Transaction/        # Transaction tracking
└── Webhook/            # Webhook processing
```

## Usage

### Implementing a Payment Provider

Implement `PaymentHandlerInterface` (starts and confirms a payment for your provider) and tag it as a payment
handler in your module's `services.yaml`. The provider SDK calls stay in your module; payment-base only sees the
handler, the events it emits and the contract it writes. Shop access (translations, shop URL, shop id) is
payment-base's own `ShopAdapterInterface`, already bound — do not bind it yourself.

### Creating a Payment Contract

```php
use OxidEsales\PaymentBase\Contract\PaymentContract;
use OxidEsales\PaymentBase\Contract\BasketSnapshot;

// Capture basket state immutably
$basketSnapshot = BasketSnapshot::fromBasket($basket);

// Create contract
$contract = new PaymentContract(
    shopId: $shopId,
    userId: $userId,
    basketSnapshot: $basketSnapshot
);

// Add conditions that must be fulfilled
$contract->addCondition('payment_authorized');
$contract->addCondition('fraud_check_passed');

// Persist contract
$contractRepository->save($contract);
```

### Handling Webhooks

```php
use OxidEsales\PaymentBase\Webhook\AbstractWebhookHandler;

class StripeWebhookHandler extends AbstractWebhookHandler
{
    protected function getTransactionIdFromPayload(array $payload): string
    {
        return $payload['data']['object']['id'];
    }

    protected function getEventTypeFromPayload(array $payload): string
    {
        return $payload['type'];
    }

    protected function processPaymentSucceeded(array $payload): void
    {
        $contract = $this->contractRepository->findByProviderReference(
            $payload['data']['object']['id']
        );

        $contract->fulfillCondition('payment_authorized');
        $this->contractRepository->save($contract);

        $this->eventDispatcher->dispatch(
            new PaymentAuthorizedEvent($contract)
        );
    }
}
```

### Event Handling

```php
use OxidEsales\PaymentBase\EventSystem\Event\Contract\ContractReadyToCommitEvent;
use OxidEsales\PaymentBase\EventSystem\SubscriberInterface;

class OrderCreationSubscriber implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ContractReadyToCommitEvent::class => 'onContractReady',
        ];
    }

    public function onContractReady(ContractReadyToCommitEvent $event): void
    {
        $contract = $event->getContract();

        // Create order from contract's basket snapshot
        $order = $this->orderService->createFromContract($contract);

        $contract->commit($order->getId());
        $this->contractRepository->save($contract);
    }
}
```

## Headless checkout (GraphQL Storefront, agents)

The contract-first checkout is available without a Twig page: the Stripe, Mollie and PayPal modules ship
`<provider>CheckoutStart / CheckoutReturn / CheckoutCancel` mutations over payment-base's `HeadlessCheckoutService`,
and the provider's webhook ends the order. **The payment method is chosen by which start mutation the client calls**
(`stripeCheckoutStart`, `mollieCheckoutStart` with an optional Mollie `method`, `paypalCheckoutStart`); the core
`placeOrder` is refused for these payments and names the mutation to use. Details, the shared result types, error codes
and the CLI scripts of the three modules: [docs/graphql-headless-checkout.md](docs/graphql-headless-checkout.md).

## Orders without a checkout (free-text line)

A provider module can make an order with its payment contract from **one free-text line** for a known customer: a merchant
charge of a saved account, a subscription renewal. No basket, no catalog article, no delivery or payment cost, no stock
change; the order total is the typed gross amount to the cent.

```php
$opened = $container->get(FreeTextOrderServiceInterface::class)->open(new FreeTextOrderRequest(
    userId: $customerId, shopId: 1, paymentId: 'oxidpaypal',
    line: new FreeTextOrderLine('Consulting, December', grossMinor: 1999, currency: 'EUR', vatRateBasisPoints: 1900),
    idempotencyKey: $key, channel: 'merchant_charge',
));
// $opened->contract is `pending` and has its order; the same key again gives the same order (`replayed`).
// A failed payment ends with ContractTerminationServiceInterface::cancel($opened->contract, 'reason').
```

Details, the provider example, the errors and the limits: [`docs/free-text-order.md`](docs/free-text-order.md).

## Admin payment API

With `oxid-admin-graphql` installed (optional), payment-base adds the payment of an order to the admin API: the rights
`ADMIN_PAYMENT_*`, `AdminOrder.paymentContract`, and `adminPaymentCapture` / `adminPaymentRefund` / `adminPaymentVoid` in front
of the provider modules' own capture, refund and cancel code, plus the answers to the admin API's order and payment-ownership
events. Without it nothing changes. [docs/admin-payment-api.md](docs/admin-payment-api.md).

## Admin assistant: where the money actions are

With the OXID Assistant Admin (`oe_admin_assistant`) active, an administrator can ask "How can I refund this order?" or
"Where do I capture a payment?". The assistant answers with the place of the function in the admin in use:

| Admin | Where the description comes from | What the assistant gives |
|---|---|---|
| Classic admin | `assistant.classic-places.yaml` of this module: `classic.payment_base_refund`, `classic.payment_base_capture`, `classic.payment_base_void` (controller `PaymentAdmin`) | The menu path "Administer Orders › Orders › open the order › tab Payment › Refund" (German: "Bestellungen verwalten › Bestellungen › …") and a link to the classic admin |
| peroxid-admin | The payment-base plugin of oxid-fe-admin (`plugins/payment-base/uiFields.ts`: `payment.refund.submit`, `payment.capture.submit`, `payment.void.submit` and the form fields) | A guide with **Show me** on the order's Payment tab |

Each place has the right of its function (`ADMIN_PAYMENT_REFUND`, `ADMIN_PAYMENT_CAPTURE`): an administrator without the
right does not get it. The help texts say what the function does (full or partial refund, capture of an
authorisation, release of an authorisation that is not captured) and when its form shows. The buttons themselves come
from the provider modules (Stripe, Mollie, PayPal); the texts name the function and the usual button labels.

The assistant reads `assistant.classic-places.yaml` of every active module in each request: no cache to clear. Change
the texts there when the Payment tab changes. Format and rules: admin-assistant `docs/api/ui-map.md`, section 4. The
test `tests/Unit/Admin/AssistantClassicPlacesTest.php` checks the ids, the controller, the rights and the texts in
English and German.

## Domain Events

### Contract Events

| Event | Trigger |
|-------|---------|
| `ContractCreatedEvent` | New contract initialized |
| `ContractTransitionedToPendingEvent` | Contract submitted for processing |
| `ContractConditionFulfilledEvent` | A condition was satisfied |
| `ContractReadyToCommitEvent` | All conditions fulfilled |
| `ContractCommittedEvent` | Order created from contract |
| `ContractFulfilledEvent` | Payment captured, process complete |
| `ContractCancelledEvent` | Contract cancelled by user/system |
| `ContractExpiredEvent` | Contract timed out |

### Payment Events

| Event | Trigger |
|-------|---------|
| `PaymentInitiatedEvent` | User starts checkout |
| `PaymentAuthorizedEvent` | Funds reserved |
| `PaymentCapturedEvent` | Funds transferred |
| `PaymentRefundedEvent` | Refund processed |
| `PaymentFailedEvent` | Payment declined |
| `WebhookReceivedEvent` | Provider webhook received |

## Development

### Running Tests

```bash
# All tests
vendor/bin/phpunit

# Unit tests only
vendor/bin/phpunit --testsuite Unit

# Integration tests only
vendor/bin/phpunit --testsuite Integration

# Single test file
vendor/bin/phpunit tests/Unit/Contract/PaymentContractTest.php

# Single test method
vendor/bin/phpunit --filter testContractTransitionsToPending
```

### Static Analysis

```bash
vendor/bin/phpstan analyse
```

## Supported Providers

The Payment Base is designed to support any payment provider with REST/SOAP API and webhooks:

- Stripe
- PayPal
- Amazon Pay
- Unzer
- TeleCash
- Adyen
- Mollie
- Klarna
- Braintree
- Square

## License

proprietary - See [LICENSE](LICENSE) for details.

## Credits

Developed by OXID eSales AG with AI assistance from Claude (Anthropic).
