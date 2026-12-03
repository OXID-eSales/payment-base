<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\PaymentBase\Tests\PhpStan\DeadCode;

use ReflectionMethod;
use ReflectionProperty;
use ShipMonk\PHPStan\DeadCode\Provider\ReflectionBasedMemberUsageProvider;
use ShipMonk\PHPStan\DeadCode\Provider\VirtualUsageData;

/**
 * Entry points of the dead-code gate (sprint 17 DC-5) that are called by a framework, not by PHP code.
 *
 * Four callers are invisible to a static call graph:
 * - GraphQLite builds the schema from attributes (`#[Field]`, `#[Query]`, `#[Mutation]`, ...);
 * - the shop calls the `events` of `metadata.php` by name;
 * - the shop's controller/model extend chain (`src/Eshop/`) and the admin controllers are called by
 *   templates and by `fnc=` request parameters;
 * - a provider module in another repository calls the free-text order seam (sprint 01 of 2026-12-03): paypal's
 *   merchant charge first, subscription renewals later. Its one entry point and the values it answers are named here
 *   instead of baselined. Remove the entry when the detector, run with the consumers' `src/` added, sees the caller.
 */
final class OxidEntryPointUsageProvider extends ReflectionBasedMemberUsageProvider
{
    private const GRAPHQLITE_ATTRIBUTE_NAMESPACE = 'TheCodingMachine\\GraphQLite\\Annotations\\';

    /** `events` of metadata.php: class => handler methods. */
    private const METADATA_EVENT_HANDLERS = [
        'OxidEsales\\PaymentBase\\Core\\Events\\ModuleLifecycle' => ['onActivate', 'onDeactivate'],
    ];

    /** What a provider module in another repository calls or reads: class => members (methods or properties). */
    private const PROVIDER_MODULE_API = [
        'OxidEsales\\PaymentBase\\Checkout\\FreeText\\FreeTextOrderServiceInterface' => ['open'],
        'OxidEsales\\PaymentBase\\Checkout\\FreeText\\FreeTextOrderService' => ['open'],
        'OxidEsales\\PaymentBase\\Checkout\\FreeText\\FreeTextOrderResult' => [
            'contract', 'orderId', 'orderNumber', 'replayed',
        ],
        'OxidEsales\\PaymentBase\\Checkout\\FreeText\\FreeTextOrderException' => ['errorCode'],
    ];

    private const SHOP_EXTEND_CHAIN_MARKER = '\\Eshop\\';
    private const ADMIN_MARKER = '\\Admin\\';

    public function isEntryPoint(ReflectionMethod $method): bool
    {
        if (!$method->isPublic()) {
            return false;
        }

        return $this->hasGraphQliteAttribute($method)
            || $this->isMetadataEventHandler($method)
            || $this->isCalledByTemplatesOrRequests($method)
            || $this->isProviderModuleApi($method->getDeclaringClass()->getName(), $method->getName());
    }

    protected function shouldMarkMethodAsUsed(ReflectionMethod $method): ?VirtualUsageData
    {
        if (!$this->isEntryPoint($method)) {
            return null;
        }

        return VirtualUsageData::withNote(
            'Called by GraphQLite, metadata.php events, a template, fnc= or a provider module'
        );
    }

    protected function shouldMarkPropertyAsRead(ReflectionProperty $property): ?VirtualUsageData
    {
        if (!$this->isProviderModuleApi($property->getDeclaringClass()->getName(), $property->getName())) {
            return null;
        }

        return VirtualUsageData::withNote('Read by a provider module that calls the free-text order seam');
    }

    private function isProviderModuleApi(string $className, string $member): bool
    {
        return in_array($member, self::PROVIDER_MODULE_API[$className] ?? [], true);
    }

    private function hasGraphQliteAttribute(ReflectionMethod $method): bool
    {
        foreach ($method->getAttributes() as $attribute) {
            if (str_starts_with($attribute->getName(), self::GRAPHQLITE_ATTRIBUTE_NAMESPACE)) {
                return true;
            }
        }

        return false;
    }

    private function isMetadataEventHandler(ReflectionMethod $method): bool
    {
        $handlers = self::METADATA_EVENT_HANDLERS[$method->getDeclaringClass()->getName()] ?? [];

        return in_array($method->getName(), $handlers, true);
    }

    private function isCalledByTemplatesOrRequests(ReflectionMethod $method): bool
    {
        $className = $method->getDeclaringClass()->getName();
        if (str_contains($className, self::SHOP_EXTEND_CHAIN_MARKER)) {
            return true;
        }

        return str_contains($className, self::ADMIN_MARKER) && str_ends_with($className, 'Controller');
    }
}
