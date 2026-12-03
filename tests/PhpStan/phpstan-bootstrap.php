<?php

/**
 * PHPStan Bootstrap File
 *
 * This file is loaded before PHPStan analyzes the codebase.
 * Define any constants or load any files needed for analysis.
 */

declare(strict_types=1);

// Define constants that may be needed during analysis
if (!defined('VENDOR_PATH')) {
    define('VENDOR_PATH', dirname(__DIR__, 2) . '/vendor/');
}

// Load custom PHPStan rules
require_once __DIR__ . '/Rules/NoConcreteClassTypeHintRule.php';

// Stub OXID core classes that PC's admin controller extends/references.
// The shop isn't in PC's composer deps (PC is a dependency of the shop,
// not the other way around), so static analysis needs explicit stubs.
if (!class_exists(\OxidEsales\Eshop\Application\Controller\Admin\AdminDetailsController::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Controller\\Admin; '
        . 'class AdminDetailsController { '
        . '  /** @var string */ protected $_sThisTemplate; '
        . '  protected array $_aViewData = []; '
        . '  public function __construct() {} '
        . '  public function render() { return $this->_sThisTemplate; } '
        . '  public function getEditObjectId(): string { return ""; } '
        . '}'
    );
}
// OPC-175 / S4 — core's restock primitive.
if (!class_exists(\OxidEsales\Eshop\Application\Model\OrderArticle::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class OrderArticle { '
        . '  public function cancelOrderArticle(): mixed { return null; } '
        . '  public function setId($id = null): mixed { return null; } '
        . '  public function save(): mixed { return true; } '
        . '  public function delete($oxid = null): bool { return true; } '
        . '  public function getFieldData(string $field): mixed { return null; } '
        // VR-21 F3 - what Stock\\OxidStockRestorationService reads and calls (core OrderArticle::storno() logic).
        // Sprint 01 (2026-12-03) - the columns the free-text order line writes; declared for static analysis only.
        . '  public mixed $oxorderarticles__oxorderid = null; '
        . '  public mixed $oxorderarticles__oxartid = null; '
        . '  public mixed $oxorderarticles__oxartnum = null; '
        . '  public mixed $oxorderarticles__oxtitle = null; '
        . '  public mixed $oxorderarticles__oxnetprice = null; '
        . '  public mixed $oxorderarticles__oxvatprice = null; '
        . '  public mixed $oxorderarticles__oxbrutprice = null; '
        . '  public mixed $oxorderarticles__oxvat = null; '
        . '  public mixed $oxorderarticles__oxnprice = null; '
        . '  public mixed $oxorderarticles__oxbprice = null; '
        . '  public mixed $oxorderarticles__oxordershopid = null; '
        . '  public \\OxidEsales\\Eshop\\Core\\Field $oxorderarticles__oxstorno;  '
        . '  public \\OxidEsales\\Eshop\\Core\\Field $oxorderarticles__oxamount;  '
        . '  public function getId(): ?string { return null; } '
        . '  public function updateArticleStock($addAmount, $allowNegativeStock = false): mixed { return null; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Application\Model\Order::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class Order { '
        // 2026-09-01 — payment-base now owns order finalization, so the stub has
        // to carry the finalizeOrder() surface the adapter uses.
        . '  const ORDER_STATE_OK = 1; '
        . '  const ORDER_STATE_PAYMENTERROR = 2; '
        . '  const ORDER_STATE_ORDEREXISTS = 3; '
        . '  const ORDER_STATE_INVALIDDELIVERY = 4; '
        . '  const ORDER_STATE_INVALIDPAYMENT = 5; '
        . '  const ORDER_STATE_MAILINGERROR = 6; '
        . '  const ORDER_STATE_INVALIDDELADDRESSCHANGED = 7; '
        . '  const ORDER_STATE_BELOWMINPRICE = 8; '
        . '  const ORDER_STATE_VOUCHERERROR = 9; '
        . '  public mixed $oxorder__oxfolder = null; '
        . '  public mixed $oxorder__oxtransid = null; '
        . '  public mixed $oxorder__oxtransstatus = null; '
        // OPC-175 / S4 — what OxidLinkedOrderEnding and OxidOrderRestock use.
        . '  public mixed $oxorder__oxpaid = null; '
        . '  public function cancelOrder(): mixed { return null; } '
        . '  /** @return list<\\OxidEsales\\Eshop\\Application\\Model\\OrderArticle> */ '
        . '  public function getOrderArticles($blExcludeCanceled = false): array { return []; } '
        . '  public mixed $oxorder__oxordernr = null; '
        . '  public mixed $oxorder__oxorderdate = null; '
        // Sprint 10 (2026-09-23) — OrderShippingAddressCopier writes these
        // OXDEL* columns; declared here purely for static analysis, the same
        // way the fields above already are (OXID's real Order/BaseModel
        // exposes them as dynamic properties at runtime, not as declared ones).
        . '  public mixed $oxorder__oxdelcompany = null; '
        . '  public mixed $oxorder__oxdelfname = null; '
        . '  public mixed $oxorder__oxdellname = null; '
        . '  public mixed $oxorder__oxdelstreet = null; '
        . '  public mixed $oxorder__oxdelstreetnr = null; '
        . '  public mixed $oxorder__oxdeladdinfo = null; '
        . '  public mixed $oxorder__oxdelcity = null; '
        . '  public mixed $oxorder__oxdelcountryid = null; '
        . '  public mixed $oxorder__oxdelstateid = null; '
        . '  public mixed $oxorder__oxdelzip = null; '
        . '  public mixed $oxorder__oxdelfon = null; '
        . '  public mixed $oxorder__oxdelfax = null; '
        . '  public mixed $oxorder__oxdelsal = null; '
        . '  public function load(string $oxid): bool { return false; } '
        . '  public function getId(): ?string { return null; } '
        . '  public function getFieldData(string $field): mixed { return null; } '
        . '  public function save(): mixed { return true; } '
        . '  public function assign($data): mixed { return true; } '
        . '  public function finalizeOrder($basket, $user, $recalculate = false): int { return 1; } '
        . '}'
    );
}

if (!class_exists(\OxidEsales\Eshop\Core\Field::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core; '
        . 'class Field { '
        . '  const T_RAW = 1; '
        . '  const T_TEXT = 2; '
        . '  public mixed $value = null; '
        . '  public function __construct($value = null, $type = 1) { $this->value = $value; } '
        . '}'
    );
}

if (!class_exists(\OxidEsales\Eshop\Application\Model\Basket::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class Basket { '
        . '  public function getProductsCount(): int { return 0; } '
        . '  public function getPrice(): mixed { return null; } '
        . '  public function getBasketCurrency(): ?object { return null; } '
        . '  public function getBasketUser(): mixed { return null; } '
        // Sprint 15 / S1 (2026-10-06) — writers UserBasketProvider uses to build
        // the basket core finalizes from an oxuserbaskets row.
        . '  public function setBasketUser(mixed $oUser): void {} '
        . '  public function addToBasket(string $sProductID, float $dAmount, mixed $aSel = null, mixed $aPersParam = null, bool $blOverride = false, bool $blBundle = false, ?string $sOldBasketItemId = null): mixed { return null; } '
        . '  public function setPayment(?string $sPaymentId = null): void {} '
        . '  public function setShipping(?string $sShippingSetId = null): void {} '
        . '  public function calculateBasket(bool $blForceUpdate = false): void {} '
        . '}'
    );
}

if (!class_exists(\OxidEsales\Eshop\Application\Model\User::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . '#[\\AllowDynamicProperties] '
        . 'class User { '
        . '  public mixed $oxuser__oxactive = null; '
        . '  public mixed $oxuser__oxrights = null; '
        . '  public mixed $oxuser__oxshopid = null; '
        . '  public mixed $oxuser__oxpassword = null; '
        . '  public function load(string $oxid): bool { return false; } '
        . '  public function getId(): ?string { return null; } '
        . '  public function getEncodedDeliveryAddress(): string { return ""; } '
        . '  public function getSelectedAddress(): mixed { return null; } '
        . '  public function getFieldData(string $name): mixed { return null; } '
        . '  public function save(): mixed { return true; } '
        . '}'
    );
}

if (!class_exists(\OxidEsales\Eshop\Core\Exception\ArticleException::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core\\Exception; '
        . 'class ArticleException extends \\Exception {}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Core\StubSession::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core; '
        . 'class StubSession { '
        . '  public function getSessionChallengeToken(): string { return ""; } '
        . '  public function getId(): string { return ""; } '
        . '  public function getVariable(string $name): mixed { return null; } '
        . '  public function setVariable(string $name, mixed $value): void {} '
        . '  public function deleteVariable(string $name): void {} '
        . '  public function getBasket(): mixed { return null; } '
        . '  public function setBasket(object $basket): void {} '
        . '}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Core\StubRequest::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core; '
        . 'class StubRequest { '
        . '  public function getRequestEscapedParameter(string $name, mixed $default = null): mixed { return $default; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Core\Registry::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core; '
        . 'class StubUtils { '
        . '  public function setHeader(string $h): void {} '
        . '  public function redirect(string $url, bool $addParams = true, int $status = 302): void {} '
        . '} '
        . 'class StubConfig { '
        . '  public function getConfigParam(string $name): mixed { return null; } '
        . '  public function getShopUrl(): string { return ""; } '
        . '  public function getShopSecureHomeUrl(): string { return ""; } '
        . '  public function getShopId(): int { return 1; } '
        . '  public function getCurrentShopUrl(): string { return ""; } '
        . '  public function getActiveShop(): ?object { return null; } '
        . '  public function getActShopCurrencyObject(): object|false { return false; } '
        . '  public function getCurrencyObject(string $name): ?\\stdClass { return null; } '
        . '  public function getModuleVar(string $name, string $moduleId): mixed { return null; } '
        . '} '
        . 'class StubLanguage { '
        . '  public function translateString(string $constant, ?int $languageId = null): string|array { return ""; } '
        . '  public function getLanguageAbbr(): string { return "en"; } '
        . '  public function getLanguageArray(): array { return []; } '
        . '  /** @return array<int, string> */ '
        . '  public function getLanguageIds(): array { return []; } '
        . '} '
        . 'class StubUtilsView { '
        . '  public function addErrorToDisplay(string $message): void { } '
        . '} '
        . 'class Registry { '
        . '  public static function getUtilsView(): StubUtilsView { return new StubUtilsView(); } '
        . '  public static function getLogger(): \\Psr\\Log\\LoggerInterface { return new \\Psr\\Log\\NullLogger(); } '
        . '  public static function getSession(): StubSession { return new StubSession(); } '
        . '  public static function getRequest(): StubRequest { return new StubRequest(); } '
        . '  public static function getUtils(): StubUtils { return new StubUtils(); } '
        . '  public static function getConfig(): StubConfig { return new StubConfig(); } '
        . '  public static function getLang(): StubLanguage { return new StubLanguage(); } '
        . '  public static function get(string $class): mixed { return null; } '
        . '}'
    );
}
if (!function_exists('oxNew')) {
    eval('function oxNew(string $class, ...$args) { return new $class(...$args); }');
}

// Sprint 119 — stub OXID internal module-configuration classes used by
// OxidPluginPathResolver. These classes live in oxideshop-ce which is NOT
// in payment-base's composer deps (PC is a library, not a shop). The stubs
// give PHPStan enough type information to analyse the class without booting
// the shop. The real implementations are injected at runtime via the shop DI.
if (!interface_exists(\OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Dao\ModuleConfigurationDaoInterface::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Configuration\\Dao; '
        . 'interface ModuleConfigurationDaoInterface { '
        . '  public function get(string $moduleId, int $shopId): '
        . '    \\OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Configuration\\DataObject\\ModuleConfiguration; '
        . '  public function exists(string $moduleId, int $shopId): bool; '
        . '}'
    );
}
if (!class_exists(\OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\DataObject\ModuleConfiguration::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Configuration\\DataObject; '
        . 'class ModuleConfiguration { '
        . '  public function getModuleSource(): string { return ""; } '
        . '  public function getId(): string { return ""; } '
        . '  public function isActivated(): bool { return false; } '
        . '  public function getModuleSetting(string $settingName): \\OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Setting\\Setting { throw new \\RuntimeException(); } '
        . '  public function addModuleSetting(\\OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Setting\\Setting $setting): static { return $this; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\EshopCommunity\Internal\Framework\Module\Setting\Setting::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Setting; '
        . 'class Setting { '
        . '  public function getValue(): mixed { return null; } '
        . '  public function setValue(mixed $value): static { return $this; } '
        . '  public function setName(string $name): static { return $this; } '
        . '}'
    );
}
if (!interface_exists(\OxidEsales\EshopCommunity\Internal\Framework\Database\QueryBuilderFactoryInterface::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Framework\\Database; '
        . 'interface QueryBuilderFactoryInterface { public function create(): \\Doctrine\\DBAL\\Query\\QueryBuilder; }'
    );
}
if (!interface_exists(\OxidEsales\EshopCommunity\Internal\Transition\Utility\BasicContextInterface::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Transition\\Utility; '
        . 'interface BasicContextInterface { '
        . '  public function getShopRootPath(): string; '
        . '  public function getCurrentShopId(): int; '
        . '}'
    );
}
if (!interface_exists(\OxidEsales\EshopCommunity\Internal\Transition\Utility\ContextInterface::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Transition\\Utility; '
        . 'interface ContextInterface extends BasicContextInterface { }'
    );
}

// Sprint 119 — stubs for ValidationApiController (extends FrontendController)
// and its OXID dependencies used in the production init() method.
if (!class_exists(\OxidEsales\Eshop\Application\Controller\FrontendController::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Controller; '
        . 'class FrontendController { '
        // Untyped like core: a stub that declares a type would hide the class-chain rule (payment-base issue #3).
        . '  public function init() {} '
        . '  public function render() { return ""; } '
        . '}'
    );
}

if (!class_exists(\OxidEsales\EshopCommunity\Internal\Container\ContainerFactory::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Container; '
        . 'class StubContainer { '
        . '  public function get(string $id): mixed { return null; } '
        . '} '
        . 'class ContainerFactory { '
        . '  private static ?self $instance = null; '
        . '  public static function getInstance(): self { if (self::$instance === null) { self::$instance = new self(); } return self::$instance; } '
        . '  public function getContainer(): StubContainer { return new StubContainer(); } '
        . '}'
    );
}

// Stub ModuleSettingServiceInterface for static analysis of the settings readers
// (SinglePaymentSettings, SingleShippingSettings, IframeCheckoutSettings,
// VoucherReleaseSettings, ReturnAccessSettings) that resolve it from the DI container.
if (!interface_exists(\OxidEsales\EshopCommunity\Internal\Framework\Module\Facade\ModuleSettingServiceInterface::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Facade; '
        . 'interface ModuleSettingServiceInterface { '
        . '  public function getBoolean(string $name, string $moduleId): bool; '
        // Sprint 15 / S5 (2026-10-06): the real facade answers a UnicodeString,
        // not a string - ReturnUrlSettings calls ->toString() on it.
        . '  public function getString(string $name, string $moduleId): \\Symfony\\Component\\String\\UnicodeString; '
        . '  public function getInteger(string $name, string $moduleId): int; '
        . '}'
    );
}

// Sprint 08 (2026-08-28) — stub ModuleSettingBridgeInterface for static analysis of
// NotFinishedOrderCleanupSettings, which resolves it from the DI container.
// The bridge, not the typed facade: OXID stores a 'num' setting as a string, so
// the facade's getInteger(): int throws a TypeError on its own stored value.
if (!interface_exists(\OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Bridge\ModuleSettingBridgeInterface::class, false)) {
    eval(
        'namespace OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Configuration\\Bridge; '
        . 'interface ModuleSettingBridgeInterface { '
        . '  public function save(string $name, mixed $value, string $moduleId): void; '
        . '  public function get(string $name, string $moduleId): mixed; '
        . '}'
    );
}

// Sprint 06 — stubs for the single-payment checkout extensions.
// PaymentController_parent / OrderController_parent are OXID virtual classes
// created by ModuleChainsGenerator at activation; they resolve in the
// extension's own namespace. Unit tests never instantiate the real parents —
// testable subclasses override the seams.
if (!class_exists(\OxidEsales\PaymentBase\Eshop\Application\Controller\PaymentController_parent::class, false)) {
    eval(
        'namespace OxidEsales\\PaymentBase\\Eshop\\Application\\Controller; '
        . 'class PaymentController_parent { '
        . '  public function render() { return ""; } '
        . '  public function getPaymentList() { return []; } '
        . '  public function getPaymentError() { return null; } '
        . '  public function getUser() { return null; } '
        . '  public function getAllSets() { return []; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\PaymentBase\Eshop\Application\Controller\OrderController_parent::class, false)) {
    eval(
        'namespace OxidEsales\\PaymentBase\\Eshop\\Application\\Controller; '
        . 'class OrderController_parent { '
        . '  public function render() { return ""; } '
        . '  public function getPayment() { return false; } '
        . '  public function getBasket() { return false; } '
        . '  public function getUser() { return null; } '
        . '  public function getShipSet() { return false; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Core\Model\BaseModel::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core\\Model; '
        . 'class BaseModel { '
        . '  public function init(string $table): void {} '
        . '  public function assign(array $values): void {} '
        . '  public function save(): mixed { return true; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Application\Model\Payment::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class Payment { '
        . '  public function load(string $oxid): bool { return false; } '
        . '  public function getId(): ?string { return null; } '
        . '  public function setId(string $oxid): void {} '
        . '  public function assign(array $values): void {} '
        . '  public function save(): mixed { return true; } '
        . '  public function loadInLang(int $language, string $oxid): bool { return false; } '
        . '  public function getDynValues(): ?array { return []; } '
        . '  public function isValidPayment($dynValue, $shopId, $user, $basketPrice, $shipSetId): bool { return false; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Application\Model\PaymentList::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class PaymentList { '
        . '  public function getPaymentList($shipSetId, $price, $user = null): array { return []; } '
        . '}'
    );
}
// Sprint 07 — DeliverySetList stub. OrderController::readAvailableDeliverySetList()
// resolves it through Registry::get(); under unit conditions there is no basket, which
// is exactly the "the shop cannot answer" case the read has to survive.
if (!class_exists(\OxidEsales\Eshop\Application\Model\DeliverySetList::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class DeliverySetList { '
        . '  public function getDeliverySetData($shipSet, $user, $basket): array { return [[], null, []]; } '
        . '}'
    );
}

// 2026-09-01 — ThankYouController_parent is an OXID virtual class created by
// ModuleChainsGenerator at activation; it resolves in the extension's own
// namespace. Unit tests never instantiate the real parent.
if (!class_exists(\OxidEsales\PaymentBase\Eshop\Application\Controller\ThankYouController_parent::class, false)) {
    eval(
        'namespace OxidEsales\\PaymentBase\\Eshop\\Application\\Controller; '
        . 'class ThankYouController_parent { '
        . '  public function render() { return ""; } '
        . '}'
    );
}

// Sprint 01 (2026-12-03) - core's list model, which holds the order lines an order writes.
if (!class_exists(\OxidEsales\Eshop\Core\Model\ListModel::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core\\Model; '
        . 'class ListModel { public function offsetSet(mixed $key, mixed $value): void {} }'
    );
}

// Sprint 09 (2026-09-03) — Order_parent, the OXID virtual class the order
// extension extends. Stubbed here rather than suppressed with
// @phpstan-ignore, so the parent calls and getId() stay type-checked.
if (!class_exists(\OxidEsales\PaymentBase\Eshop\Application\Model\Order_parent::class, false)) {
    eval(
        'namespace OxidEsales\\PaymentBase\\Eshop\\Application\\Model; '
        . 'class Order_parent { '
        // STRP-176 (2026-10-26) — what the deferred sendOrderByEmail() uses.
        . '  const ORDER_STATE_MAILINGERROR = 0; '
        . '  const ORDER_STATE_OK = 1; '
        . '  protected $_oUser = null; '
        . '  protected $_oBasket = null; '
        . '  protected $_oPayment = null; '
        . '  public function delete($sOxId = null) { return true; } '
        . '  public function cancelOrder() {} '
        . '  public function getId() { return ""; } '
        . '  public function getShopId() { return 1; } '
        . '  public function save() { return true; } '
        . '  protected function sendOrderByEmail($oUser = null, $oBasket = null, $oPayment = null) { return 1; } '
        // OPC-175 — what rewriteFromBasket() uses of core's Order.
        . '  protected $_oPaymentType = null; '
        . '  /** @return list<\\OxidEsales\\Eshop\\Application\\Model\\OrderArticle> */ '
        . '  public function getOrderArticles($blExcludeCanceled = false): array { return []; } '
        . '  public function finalizeOrder(\\OxidEsales\\Eshop\\Application\\Model\\Basket $oBasket, $oUser, $blRecalculatingOrder = false): int { return 1; } '
        . '  protected function markVouchers($oBasket, $oUser): void {} '
        . '  protected function setOrderStatus($sStatus): void {} '
        . '  protected function updateOrderDate(): void {} '
        . '  public function getPaymentType(): mixed { return null; } '
        // Sprint 01 (2026-12-03) - what writeFreeTextLine() and the cancel step use of core's Order (the columns are
        // model fields at runtime; declared here for static analysis only, like the oxorder__* of the Order stub above).
        . '  public mixed $oxorder__oxfolder = null; '
        . '  public mixed $oxorder__oxtransstatus = null; '
        . '  public mixed $oxorder__oxisnettomode = null; '
        . '  public mixed $oxorder__oxtotalnetsum = null; '
        . '  public mixed $oxorder__oxtotalbrutsum = null; '
        . '  public mixed $oxorder__oxtotalordersum = null; '
        . '  public mixed $oxorder__oxartvat1 = null; '
        . '  public mixed $oxorder__oxartvatprice1 = null; '
        . '  public mixed $oxorder__oxdelcost = null; '
        . '  public mixed $oxorder__oxpaycost = null; '
        . '  public mixed $oxorder__oxwrapcost = null; '
        . '  public mixed $oxorder__oxgiftcardcost = null; '
        . '  public mixed $oxorder__oxvoucherdiscount = null; '
        . '  public mixed $oxorder__oxdiscount = null; '
        . '  public mixed $oxorder__oxlang = null; '
        . '  public mixed $oxorder__oxcurrency = null; '
        . '  public mixed $oxorder__oxcurrate = null; '
        . '  public function setId($sOxId = null): mixed { return null; } '
        . '  protected function assignUserInformation($oUser): void {} '
        . '  protected function setPayment($sPaymentid): mixed { return null; } '
        . '  public function setOrderArticleList($oOrderArticleList): void {} '
        . '  protected function resetVats(): void {} '
        . '  public function getOrderLanguage(): int { return 0; } '
        . '  protected function setNumber(): bool { return true; } '
        . '  public function getDelAddressInfo() { return null; } '
        . '}'
    );
}

// OPC-175 (2026-10-29) — Voucher_parent, the OXID virtual class the voucher
// extension extends, and core's VoucherException it throws. Stubbed with the
// members the extension uses, so the parent calls stay type-checked.
if (!class_exists(\OxidEsales\Eshop\Application\Model\Voucher::class, false)) {
    eval('namespace OxidEsales\\Eshop\\Application\\Model; class Voucher {}');
}
if (!class_exists(\OxidEsales\Eshop\Core\Exception\VoucherException::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core\\Exception; '
        . 'class VoucherException extends \\Exception { '
        . '  public function setMessage(string $message): void {} '
        . '  public function setVoucherNr(string $voucherNr): void {} '
        . '}'
    );
}
if (!class_exists(\OxidEsales\PaymentBase\Eshop\Application\Model\Voucher_parent::class, false)) {
    eval(
        'namespace OxidEsales\\PaymentBase\\Eshop\\Application\\Model; '
        . 'class Voucher_parent { '
        . '  public function getFieldData(string $field): mixed { return null; } '
        . '  public function getViewName(): string { return "oxvouchers"; } '
        . '  public function getSerie(): VoucherSerieStub { return new VoucherSerieStub(); } '
        . '  protected function isAvailable() { return true; } '
        . '  protected function isAvailableInOtherOrder($oUser) { return true; } '
        . '} '
        . 'class VoucherSerieStub { public function getFieldData(string $field): mixed { return null; } }'
    );
}

// STRP-176 (2026-10-26) — core's Email, which the Order extension asks
// oxNew() for (the end of the Email chain). Stubbed for the same reason as
// Order_parent: known to static analysis instead of ignored.
if (!class_exists(\OxidEsales\Eshop\Core\Email::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core; '
        . 'class Email { '
        . '  public function setSmtp($shop = null) {} '
        . '  public function setFrom($address, $name = "", $auto = true) { return true; } '
        . '  public function setRecipient($address = null, $name = null) {} '
        . '  public function setReplyTo($email = null, $name = null) {} '
        . '  public function addCC($address, $name = "") { return true; } '
        . '  public function addBCC($address, $name = "") { return true; } '
        . '  public function setSubject($subject = null) {} '
        . '  public function setBody($body = null, $clearSid = true) {} '
        . '  public function setAltBody($altBody = null, $clearSid = true) {} '
        . '  public function send() { return true; } '
        . '}'
    );
}

// STRP-176 (2026-10-26) — core's Shop, which OxidShopMailSender loads for the
// SMTP settings of the order's shop.
if (!class_exists(\OxidEsales\Eshop\Application\Model\Shop::class, false)) {
    eval('namespace OxidEsales\\Eshop\\Application\\Model; class Shop { public function load($oxid) { return true; } public function getFieldData(string $field): mixed { return null; } }');
}

// STRP-176 (2026-10-26) — Email_parent, the virtual class of the Email
// extension: the PHPMailer / core Email members the capture reads.
if (!class_exists(\OxidEsales\PaymentBase\Eshop\Core\Email_parent::class, false)) {
    eval(
        'namespace OxidEsales\\PaymentBase\\Eshop\\Core; '
        . 'class Email_parent { '
        . '  public $From = ""; '
        . '  public $FromName = ""; '
        . '  public function send() { return true; } '
        . '  public function getRecipient() { return []; } '
        . '  public function getReplyTo() { return []; } '
        . '  public function getCcAddresses() { return []; } '
        . '  public function getBccAddresses() { return []; } '
        . '  public function getFrom() { return ""; } '
        . '  public function getFromName() { return ""; } '
        . '  public function getSubject() { return ""; } '
        . '  public function getBody() { return ""; } '
        . '  public function getAltBody() { return ""; } '
        . '  public function sendOrderEmailToUser($order, $subject = null) { return true; } '
        . '  public function sendOrderEmailToOwner($order, $subject = null) { return true; } '
        . '}'
    );
}

// Sprint 15 / S1 (2026-10-06) — the persisted basket of a headless checkout
// (`oxuserbaskets` / `oxuserbasketitems`) that UserBasketProvider reads.
if (!class_exists(\OxidEsales\Eshop\Application\Model\UserBasket::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . '#[\\AllowDynamicProperties] '
        . 'class UserBasket { '
        . '  public mixed $oxuserbaskets__oxuserid = null; '
        . '  public mixed $oxuserbaskets__oxtitle = null; '
        . '  public mixed $oxuserbaskets__oxpublic = null; '
        . '  public mixed $oxuserbaskets__oegql_paymentid = null; '
        . '  public mixed $oxuserbaskets__oegql_deliverymethodid = null; '
        . '  public function load(string $oxid): bool { return false; } '
        . '  public function getId(): ?string { return null; } '
        . '  public function getFieldData(string $field): mixed { return null; } '
        . '  /** @return list<\\OxidEsales\\Eshop\\Application\\Model\\UserBasketItem> */ '
        . '  public function getItems(bool $blReload = false, bool $blActiveCheck = true): array { return []; } '
        . '  public function delete(?string $oxid = null): bool { return true; } '
        . '  public function setId(?string $oxid = null): string { return (string) $oxid; } '
        . '  public function save(): mixed { return true; } '
        . '  public function addItemToBasket(?string $productId = null, ?float $amount = null, mixed $sel = null, bool $override = false, mixed $persParam = null): mixed { return null; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\Eshop\Application\Model\UserBasketItem::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class UserBasketItem { '
        . '  public function getFieldData(string $field): mixed { return null; } '
        . '  public function getSelList(): mixed { return null; } '
        . '  public function getPersParams(): mixed { return null; } '
        . '}'
    );
}

// Sprint 15 / S5 (2026-10-06) — symfony/string ships with the shop, not with
// payment-base's own vendor; the facade stub above returns it.
if (!class_exists(\Symfony\Component\String\UnicodeString::class, false)) {
    eval(
        'namespace Symfony\\Component\\String; '
        . 'class UnicodeString { '
        . '  public function toString(): string { return ""; } '
        . '  public function __toString(): string { return ""; } '
        . '}'
    );
}

// Sprint 15 / S6 (2026-10-06) — the GraphQL glue implements graphql-base /
// GraphQLite / graphql-storefront / Symfony contracts that ship with the shop,
// not with payment-base's own vendor. Minimal stubs so the glue is analysable.
if (!interface_exists(\OxidEsales\GraphQL\Base\Framework\NamespaceMapperInterface::class, false)) {
    eval(
        'namespace OxidEsales\\GraphQL\\Base\\Framework; '
        . 'interface NamespaceMapperInterface { '
        . '  public function getControllerNamespaceMapping(): array; '
        . '  public function getTypeNamespaceMapping(): array; '
        . '} '
        . 'interface PermissionProviderInterface { public function getPermissions(): array; }'
    );
}
if (!class_exists(\GraphQL\Error\Error::class, false)) {
    eval('namespace GraphQL\\Error; class Error extends \\Exception { protected array $extensions = []; public function getExtensions(): array { return $this->extensions; } }');
}
if (!class_exists(\OxidEsales\GraphQL\Base\Exception\Error::class, false)) {
    eval(
        'namespace OxidEsales\\GraphQL\\Base\\Exception; '
        . 'abstract class Error extends \\GraphQL\\Error\\Error { '
        . '  public function __construct(string $message, protected $code = 0, ?\\Throwable $previous = null, protected string $category = "Exception", array $extensions = []) { parent::__construct($message, 0, $previous); $this->extensions = $extensions; } '
        . '  public function getCategory(): string { return $this->category; } '
        . '} '
        . 'class ErrorCategories { '
        . '  public const PERMISSIONERRORS = "permissionerror"; public const TOKENERRORS = "tokenerror"; '
        . '  public const CONFIGURATIONERROR = "configurationerror"; public const REQUESTERROR = "requesterror"; '
        . '}'
    );
}
if (!class_exists(\TheCodingMachine\GraphQLite\Types\ID::class, false)) {
    eval(
        'namespace TheCodingMachine\\GraphQLite\\Types; '
        . 'class ID { public function __construct(private mixed $value) {} public function val(): mixed { return $this->value; } public function __toString(): string { return (string) $this->value; } }'
    );
}
if (!class_exists(\TheCodingMachine\GraphQLite\Annotations\Type::class, false)) {
    eval(
        'namespace TheCodingMachine\\GraphQLite\\Annotations; '
        . '#[\\Attribute(\\Attribute::TARGET_CLASS)] class Type { public function __construct(mixed ...$args) {} } '
        . '#[\\Attribute(\\Attribute::TARGET_METHOD)] class Field { public function __construct(mixed ...$args) {} } '
        . '#[\\Attribute(\\Attribute::TARGET_METHOD)] class Factory { public function __construct(mixed ...$args) {} }'
    );
}
// Sealed client config: the query attributes and graphql-base's bearer-token service.
if (!class_exists(\TheCodingMachine\GraphQLite\Annotations\Query::class, false)) {
    eval(
        'namespace TheCodingMachine\\GraphQLite\\Annotations; '
        . '#[\\Attribute(\\Attribute::TARGET_METHOD)] class Query { public function __construct(mixed ...$args) {} } '
        . '#[\\Attribute(\\Attribute::TARGET_METHOD)] class Right { public function __construct(mixed ...$args) {} }'
    );
}
if (!class_exists(\OxidEsales\GraphQL\Base\Service\Token::class, false)) {
    eval(
        'namespace OxidEsales\\GraphQL\\Base\\Service; '
        . 'class Token { '
        . '  public const CLAIM_TOKENID = "tokenid"; '
        . '  public function getTokenClaim(string $claim, mixed $default = null): mixed { return $default; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\GraphQL\Storefront\Basket\Event\BeforePlaceOrder::class, false)) {
    eval(
        'namespace OxidEsales\\GraphQL\\Storefront\\Basket\\Event; '
        . 'final class BeforePlaceOrder { '
        . '  public function __construct(private \\TheCodingMachine\\GraphQLite\\Types\\ID $basketId) {} '
        . '  public function getBasketId(): \\TheCodingMachine\\GraphQLite\\Types\\ID { return $this->basketId; } '
        . '}'
    );
}
// Sprint 139c - the Order type extension: the ExtendType attribute and the storefront's Order data type.
if (!class_exists(\TheCodingMachine\GraphQLite\Annotations\ExtendType::class, false)) {
    eval(
        'namespace TheCodingMachine\\GraphQLite\\Annotations; '
        . '#[\\Attribute(\\Attribute::TARGET_CLASS)] class ExtendType { public function __construct(mixed ...$args) {} }'
    );
}
if (!class_exists(\OxidEsales\GraphQL\Storefront\Order\DataType\Order::class, false)) {
    eval(
        'namespace OxidEsales\\GraphQL\\Storefront\\Order\\DataType; '
        . 'final class Order { '
        . '  public function __construct(private \\OxidEsales\\Eshop\\Application\\Model\\Order $order) {} '
        . '  public function getEshopModel(): \\OxidEsales\\Eshop\\Application\\Model\\Order { return $this->order; } '
        . '}'
    );
}
if (!interface_exists(\Symfony\Component\EventDispatcher\EventSubscriberInterface::class, false)) {
    eval(
        'namespace Symfony\\Component\\EventDispatcher; '
        . 'interface EventSubscriberInterface { public static function getSubscribedEvents(): array; }'
    );
}

// Sprint 15 / S7 (2026-10-06) — GuestUserResolver maps ISO 3166-1 alpha-2 to the shop's country id.
if (!class_exists(\OxidEsales\Eshop\Application\Model\Country::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . 'class Country { public function getIdByCode(string $code): mixed { return null; } }'
    );
}
if (!class_exists(\OxidEsales\Eshop\Application\Model\Address::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Application\\Model; '
        . '#[\\AllowDynamicProperties] '
        . 'class Address { public function save(): mixed { return true; } public function getId(): ?string { return null; } '
        . '  public function getFieldData(string $name): mixed { return null; } }'
    );
}
if (!class_exists(\OxidEsales\Eshop\Core\DatabaseProvider::class, false)) {
    eval(
        'namespace OxidEsales\\Eshop\\Core; '
        . 'class StubDb { public function getOne(string $sql, array $params = []): mixed { return null; } '
        . '  public function getRow(string $sql, array $params = []): mixed { return null; } '
        . '  public function execute(string $sql, array $params = []): mixed { return null; } '
        // OPC-175: the order rewrite runs in one transaction.
        . '  public function startTransaction(): void {} '
        . '  public function commitTransaction(): void {} '
        . '  public function rollbackTransaction(): void {} } '
        . 'class DatabaseProvider { public static function getDb(): StubDb { return new StubDb(); } }'
    );
}

// A10 - the optional oxid-admin-graphql classes the admin payment API relies on (shared with the unit suite).
require_once __DIR__ . '/../Support/admin-api-stubs.php';

// SEAL-1 - the optional sealed-channel module (oxid-esales/sealed-channel). payment-base does not require it: its
// primitives are used when the module is installed (SealedChannelSealPrimitives), and the analysis of payment-base alone
// has to know their signatures.
if (!class_exists(\OxidEsales\SealedChannel\Crypto\P256::class, false)) {
    eval(
        'namespace OxidEsales\\SealedChannel\\Crypto; '
        . 'final class P256 { '
        . '  public static function publicKeyFromRaw(string $point): \\OpenSSLAsymmetricKey { throw new \\LogicException(); } '
        . '  public static function sharedSecret(\\OpenSSLAsymmetricKey $private, \\OpenSSLAsymmetricKey $peerPublic): string { return ""; } '
        . '  public static function rawPublicKey(\\OpenSSLAsymmetricKey $key): string { return ""; } '
        . '}'
    );
}
if (!class_exists(\OxidEsales\SealedChannel\Crypto\GcmBox::class, false)) {
    eval(
        'namespace OxidEsales\\SealedChannel\\Crypto; '
        . 'final class GcmBox { '
        . '  public static function encrypt(string $key, string $iv, string $aad, string $plaintext): string { return ""; } '
        . '}'
    );
}
