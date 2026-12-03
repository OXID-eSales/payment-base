<?php

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use ReflectionClass;

/**
 * PHPStan rule that enforces using interfaces instead of concrete classes for method parameters.
 *
 * This rule implements the Liskov Substitution Principle (LSP) by requiring that:
 * - Method parameters use interfaces, not concrete classes
 *
 * Exceptions (allowed concrete classes):
 * - PHP built-in classes (DateTime, Exception, ReflectionClass, etc.)
 * - Value objects and entities (classes in Contract/ namespace)
 * - Test doubles and mocks
 *
 * @implements Rule<ClassMethod>
 */
final class NoConcreteClassTypeHintRule implements Rule
{
    /**
     * Allowed concrete class patterns (regex).
     * These are exceptions where concrete classes are acceptable.
     *
     * @var array<string>
     */
    private const ALLOWED_PATTERNS = [
        // PHP built-in classes
        '#^(DateTime|DateTimeImmutable|DateTimeInterface|Exception|Error|Throwable)#',
        '#^Reflection#',
        '#^OpenSSLAsymmetricKey$#', // PHP's final OpenSSL key handle: the language offers no interface for it
        '#^OxidEsales\\\\GraphQL\\\\Base\\\\Service\\\\Token$#', // graphql-base's bearer-token service (optional package, no interface)
        '#^(stdClass|ArrayObject|SplFileInfo|Closure)#',

        // Doctrine DBAL (infrastructure)
        '#^Doctrine\\\\DBAL\\\\#',

        // Value objects, entities, and DTOs (domain objects are allowed as concrete)
        '#\\\\Contract\\\\#',
        '#\\\\Entity\\\\#',
        '#\\\\ValueObject\\\\#',
        '#\\\\Event\\\\#',
        '#\\\\Request\\\\#',  // Request DTOs
        '#\\\\Response\\\\#', // Response DTOs
        '#\\\\Result\\\\#',   // Result value objects
        '#\\\\Return\\\\#',   // Return resolution DTOs (Sprint A)
        '#\\\\Transaction\\\\#', // Transaction entities
        '#\\\\Webhook\\\\#',  // Webhook entities
        '#\\\\Order\\\\#',    // Order entities
        '#\\\\Admin\\\\Panel\\\\#', // Sprint I admin-panel DTOs (context + renderable)
        '#\\\\Admin\\\\PaymentAdminActionDispatcher$#', // Sprint I admin action dispatcher
        '#\\\\Reconciliation\\\\(ReconciliationResult|ProviderPaymentStatus)$#', // VR-25 D1: final result VOs
        '#\\\\Validation\\\\RuleSet$#',                // Sprint 119: RuleSet is a final VO — no interface needed
        '#\\\\Validation\\\\Guard\\\\ValidationRequestContext$#', // Sprint 119: immutable request-context VO — single concrete type
        '#\\\\Eshop\\\\Core\\\\Price$#',                          // Sprint 125: OXID core Price is a concrete value-type, no interface exists
        // STRP-176 (2026-10-26): OXID's Email and Shop models, which the mail sender drives; no interfaces exist.
        '#^OxidEsales\\\\Eshop\\\\Core\\\\Email$#',
        '#^OxidEsales\\\\Eshop\\\\Application\\\\Model\\\\Shop$#',
        // 2026-09-01: payment-base took ownership of order finalization, which
        // means handling OXID's own Basket, User and Order models. OXID ships no
        // interfaces for them — same reason Price is listed above. The rule is
        // about not depending on *our* concretions.
        '#\\\\Eshop\\\\Application\\\\Model\\\\(Basket|User|Order|OrderArticle|UserBasket|UserBasketItem|Address)$#',  // VR-21 F3: + the order line the stock restoration walks;  // Sprint 15 / S1 (2026-10-06): + the persisted basket of a headless checkout; 140a: + the delivery address of a guest
        // Sprint 10 (2026-09-23): pure billing-to-shipping field mapping with
        // one implementation and one caller (OxidShopOrderService) — CLAUDE.md
        // "one impl before an interface", same reasoning as the RuleSet /
        // ValidationRequestContext VOs above.
        '#\\\\Adapter\\\\OrderShippingAddressCopier$#',
        // Sprint 15 / S6 (2026-10-06): the return responder has one implementation and is wired by
        // the providers' services.yaml too; the headless service composes it as is.
        '#\\\\Controller\\\\CheckoutReturnResponder$#',
        // Sprint 15 / S4 (2026-10-06): readonly DTOs of the commit service - a
        // payment confirmation in and an outcome out; values, not behaviour.
        '#\\\\Service\\\\Commit\\\\(PaymentConfirmation|CommitOutcome)$#',
        // STRP-176 (2026-10-26): the readonly copy of an order mail core rendered - a value, not behaviour.
        '#\\\\Mail\\\\(DeferredOrderMail|ClaimedOrderMails)$#',
        // Sprint 15 / S6 (2026-10-06): the headless checkout's readonly request / result DTOs.
        '#\\\\Checkout\\\\Headless\\\\Headless(StartRequest|StartResult|ReturnResult|CancelResult)$#',
        // Sprint 140a: the guest checkout's readonly values - details in, shop user out.
        '#\\\\Checkout\\\\Headless\\\\Guest(Details|Address|User)$#',
        // Sprint 140b: the refusal the guest input factories wrap (a final exception, a value to carry) and GraphQLite's
        // ID scalar wrapper, which the factory arguments must be typed with for GraphQLite to emit `ID`.
        '#\\\\Checkout\\\\Headless\\\\HeadlessCheckoutException$#',
        '#^TheCodingMachine\\\\GraphQLite\\\\Types\\\\ID$#',
        // GraphQL result types are values handed to GraphQLite; graphql-base's own types are concrete too.
        '#\\\\GraphQL\\\\DataType\\\\#',
        // A10: the admin payment API - its GraphQL types, and the readonly values its service layer passes around
        // (a payment's read model, a refusal, an operation's request and outcome, an idempotency claim): values, not behaviour.
        '#\\\\GraphQL\\\\Admin\\\\DataType\\\\#',
        '#\\\\GraphQL\\\\Admin\\\\Service\\\\(PaymentContractDetails|PaymentTransactionDetails|PaymentRefusal|PaymentOperationResult|AdminPaymentOperation|IdempotencyClaim|AdminStateHelp|AdminStateHelpRow|LazyActionBounds)$#',
        '#\\\\Admin\\\\Help\\\\ContractStateHelpRow$#', // PAY-1: the final readonly row VO of the shared state Help
        // A10: the admin API's final classes with no interface (optional package, like graphql-base's Token above):
        // its audit recorder, its step-up guard, the current admin session (PAY-10) and the payment-ownership event.
        '#^OxidEsales\\\\GraphQL\\\\Admin\\\\(Audit\\\\Service\\\\AuditRecorder|Mfa\\\\Service\\\\StepUp|Checkout\\\\DataType\\\\AdminPaymentOwnership)$#',

        // VR-23 T1: the late-money and payment-at-risk values - final readonly VOs and enums, values not behaviour.
        '#\\\\AtRisk\\\\(AtRiskReason|PaymentAtRisk)$#',
        '#\\\\LateMoney\\\\(LateMoneyKind|LateMoneyOutcome|ProviderPaymentState|ProviderPaymentStatus)$#',
        // VR-22 A3: the money path's readonly values (the requests and results of the provider gateways, a policy's
        // decision, a capture booking) and the classic admin's money-action adapter (one implementation, like the
        // PaymentAdminActionDispatcher above); and the admin API's final MFA setting (optional package, no interface).
        '#\\\\Payment\\\\(CaptureRequest|RefundRequest|CancelRequest|CaptureResult|RefundResult|CaptureBooking|PolicyDecision)$#',
        '#\\\\Admin\\\\ClassicMoneyActionAdapter$#',
        '#^OxidEsales\\\\GraphQL\\\\AdminApi\\\\Mfa\\\\Service\\\\MfaSettings$#',

        // Sprint 01 (2026-12-03): the free-text order's final readonly values - what the merchant typed, in and out of
        // the one entry point. Values, not behaviour: no second implementation can exist.
        '#\\\\Checkout\\\\FreeText\\\\FreeTextOrder(Request|Line)$#',

        // Test classes
        '#Test$#',
        '#Mock#',
        '#Stub#',
        '#Fake#',

        // PSR interfaces (these ARE interfaces, but check just in case)
        '#^Psr\\\\#',
    ];

    public function getNodeType(): string
    {
        return ClassMethod::class;
    }

    /**
     * @param ClassMethod $node
     * @return array<int, \PHPStan\Rules\RuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        return $this->checkMethodParameters($node, $scope);
    }

    /**
     * @return array<int, \PHPStan\Rules\RuleError>
     */
    private function checkMethodParameters(ClassMethod $method, Scope $scope): array
    {
        $errors = [];

        foreach ($method->params as $param) {
            if ($param->type === null) {
                continue;
            }

            $typeName = $this->getTypeName($param->type);
            if ($typeName === null) {
                continue;
            }

            if ($this->isViolation($typeName)) {
                $paramName = $param->var instanceof Node\Expr\Variable && is_string($param->var->name)
                    ? $param->var->name
                    : 'unknown';

                $errors[] = RuleErrorBuilder::message(
                    sprintf(
                        'Parameter $%s uses concrete class "%s" instead of an interface. ' .
                        'Use an interface to follow Liskov Substitution Principle.',
                        $paramName,
                        $typeName
                    )
                )->identifier('lsp.concreteClassParameter')->build();
            }
        }

        return $errors;
    }

    private function getTypeName(Node $typeNode): ?string
    {
        if ($typeNode instanceof Node\Name) {
            return $typeNode->toString();
        }

        if ($typeNode instanceof Node\Name\FullyQualified) {
            return $typeNode->toString();
        }

        if ($typeNode instanceof Node\NullableType) {
            return $this->getTypeName($typeNode->type);
        }

        if ($typeNode instanceof Node\UnionType || $typeNode instanceof Node\IntersectionType) {
            // For union/intersection types, check each type individually
            // Return null to skip - this gets complex
            return null;
        }

        if ($typeNode instanceof Node\Identifier) {
            // Built-in types like 'string', 'int', 'array', 'object', etc.
            return null;
        }

        return null;
    }

    private function isViolation(string $className): bool
    {
        // Check if it's in the allowed patterns
        foreach (self::ALLOWED_PATTERNS as $pattern) {
            if (preg_match($pattern, $className)) {
                return false;
            }
        }

        // Check if the class exists and is an interface (then it's fine)
        if (interface_exists($className) || trait_exists($className)) {
            return false;
        }

        // Check if it's abstract - abstract classes are borderline acceptable
        if (class_exists($className)) {
            try {
                $reflection = new ReflectionClass($className);
                if ($reflection->isInterface() || $reflection->isAbstract()) {
                    return false;
                }
                // It's a concrete class - this is a violation
                return true;
            } catch (\ReflectionException $e) {
                // Can't reflect, assume it's okay
                return false;
            }
        }

        // Class doesn't exist (maybe not autoloaded), assume it's okay
        return false;
    }
}
