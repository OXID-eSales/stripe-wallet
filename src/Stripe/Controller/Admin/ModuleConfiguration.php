<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Controller\Admin;

use OxidEsales\Payments\Stripe\Controller\StripeConnectRelayController;
use OxidEsales\Payments\Stripe\Core\ShopParameter;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Bridge\ModuleSettingBridgeInterface;
use OxidEsales\Payments\Stripe\Adapter\Helper\ResponseHeaders;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;
use OxidEsales\Payments\Stripe\Core\WebhookEndpointKeys;
use OxidEsales\Payments\Stripe\Module;
use OxidEsales\Payments\Stripe\Service\ConfigurationValidatorInterface;
use OxidEsales\Payments\Stripe\Service\Exception\WebhookRegistrationException;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Service\ShopStripeAccountInterface;
use OxidEsales\Payments\Stripe\Service\WebhookEndpointRegistrarInterface;
use OxidEsales\Payments\Stripe\Service\WebhookEndpointRegistrationResult;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Extended admin ModuleConfiguration controller for Stripe module settings.
 *
 * OXID class extensions cannot use standard constructor DI because
 * ModuleConfiguration_parent is a virtual class created at runtime by OXID's
 * class-chain system; we resolve services lazily via ContainerFactory and route
 * them through a `protected initializeWebhookCollaborators()` seam for tests.
 *
 * Hosts:
 *   - "Create webhooks" AJAX action          : stripeCreateWebhookEndpoint()
 *   - "Clear all webhooks" AJAX action       : stripeClearAllWebhookEndpoints()
 *   - View helpers consumed by the module_config Twig extension.
 *
 * Storage:
 *   - Per-mode endpoint ID + signing secret (`sStripeWebhookEndpointIdTest/Live`,
 *     `sStripeWebhookEndpointSecretTest/Live`) live in oxconfig (module-namespaced).
 *     This keeps them OUT of the editable module_config form.
 *   - The registered URL (`sStripeWebhookEndpoint`) is ALSO written as a module
 *     setting so the admin sees it in the form on the next reload. The secret is not.
 */
class ModuleConfiguration extends ModuleConfiguration_parent
{
    /**
     * Stripe Connect onboarding middleware URL for test mode.
     * Kept here rather than in StripeDefinitions to isolate admin-UI routing
     * from the core payment definitions. The middleware hosts are dev-osm (test) and osm (live);
     * stripe-middleware-test.oxid-esales.com answers 404.
     */
    private const CONNECT_MIDDLEWARE_TEST_URL = 'https://dev-osm.oxid-esales.com/stripe-connect';

    /**
     * Stripe Connect onboarding middleware URL for live mode.
     */
    private const CONNECT_MIDDLEWARE_LIVE_URL = 'https://osm.oxid-esales.com/stripe-connect';

    private ?ModuleConfigurationServiceInterface $moduleConfig = null;
    private ?WebhookEndpointRegistrarInterface $webhookRegistrar = null;
    private ?LoggerInterface $webhookLogger = null;
    private ?ThrowableSummaryInterface $throwableSummary = null;
    private ?ConfigurationValidatorInterface $configurationValidator = null;
    private ?ModuleSettingBridgeInterface $moduleSettingBridge = null;

    private function getModuleConfig(): ModuleConfigurationServiceInterface
    {
        if ($this->moduleConfig === null) {
            /** @var ModuleConfigurationServiceInterface $service */
            $service = ContainerFactory::getInstance()
                ->getContainer()
                ->get(ModuleConfigurationServiceInterface::class);
            $this->moduleConfig = $service;
        }
        return $this->moduleConfig;
    }

    private function getWebhookRegistrar(): WebhookEndpointRegistrarInterface
    {
        if ($this->webhookRegistrar === null) {
            /** @var WebhookEndpointRegistrarInterface $registrar */
            $registrar = ContainerFactory::getInstance()
                ->getContainer()
                ->get(WebhookEndpointRegistrarInterface::class);
            $this->webhookRegistrar = $registrar;
        }
        return $this->webhookRegistrar;
    }

    /**
     * VR-23 T3: the Stripe account of the shop's key is kept per mode; the webhook only handles its events.
     *
     * Overridable in test subclasses so unit tests do not depend on the OXID DI container.
     */
    protected function rememberShopStripeAccount(): void
    {
        /** @var ShopStripeAccountInterface $account */
        $account = ContainerFactory::getInstance()
            ->getContainer()
            ->get(ShopStripeAccountInterface::class);
        $account->remember();
    }

    private function getWebhookLogger(): LoggerInterface
    {
        if ($this->webhookLogger === null) {
            $container = ContainerFactory::getInstance()->getContainer();
            $logger = $container->has(LoggerInterface::class)
                ? $container->get(LoggerInterface::class)
                : new NullLogger();
            assert($logger instanceof LoggerInterface);
            $this->webhookLogger = $logger;
        }
        return $this->webhookLogger;
    }

    private function getThrowableSummary(): ThrowableSummaryInterface
    {
        if ($this->throwableSummary === null) {
            $summary = ContainerFactory::getInstance()->getContainer()->get(ThrowableSummaryInterface::class);
            assert($summary instanceof ThrowableSummaryInterface);
            $this->throwableSummary = $summary;
        }

        return $this->throwableSummary;
    }

    protected function getConfigurationValidator(): ConfigurationValidatorInterface
    {
        if ($this->configurationValidator === null) {
            /** @var ConfigurationValidatorInterface $validator */
            $validator = ContainerFactory::getInstance()
                ->getContainer()
                ->get(ConfigurationValidatorInterface::class);
            $this->configurationValidator = $validator;
        }
        return $this->configurationValidator;
    }

    private function getModuleSettingBridge(): ModuleSettingBridgeInterface
    {
        if ($this->moduleSettingBridge === null) {
            $bridge = ContainerFactory::getInstance()
                ->getContainer()
                ->get(ModuleSettingBridgeInterface::class);
            assert($bridge instanceof ModuleSettingBridgeInterface);
            $this->moduleSettingBridge = $bridge;
        }
        return $this->moduleSettingBridge;
    }

    /**
     * Constructor seam — test subclasses bypass parent::__construct() and call
     * this directly with mocked collaborators.
     */
    protected function initializeWebhookCollaborators(
        WebhookEndpointRegistrarInterface $registrar,
        ModuleConfigurationServiceInterface $moduleConfig,
        LoggerInterface $logger,
        ThrowableSummaryInterface $throwableSummary
    ): void {
        $this->webhookRegistrar = $registrar;
        $this->moduleConfig     = $moduleConfig;
        $this->webhookLogger    = $logger;
        $this->throwableSummary = $throwableSummary;
    }

    /**
     * Returns true when the admin edit context is the Stripe module itself.
     *
     * Used by the module_config template to conditionally render Stripe-specific
     * settings panels. The name `stripeIsStripe` is load-bearing in the Twig
     * template (module_config.html.twig:239) and must not be changed without
     * updating the template reference.
     *
     * @return bool
     */
    public function stripeIsStripe(): bool
    {
        return $this->getEditObjectId() == Module::MODULE_ID;
    }

    /**
     * Get API key validation error message for template display.
     *
     * Returns an error message if the publishable key and secret key
     * appear to be from different Stripe accounts, null if they match.
     *
     * @return string|null Error message or null if keys are valid
     */
    public function stripeGetKeyValidationError(): ?string
    {
        return $this->getConfigurationValidator()->getKeyValidationError();
    }

    /**
     * Generate Stripe Connect URL for onboarding
     *
     * @param string $sVarName
     * @return string
     */
    public function stripeGetConnectUrl(string $sVarName): string
    {
        $sMode = $sVarName === 'sStripeTestToken' ? StripeDefinitions::MODE_TEST : StripeDefinitions::MODE_LIVE;
        $redirectUrl = $this->connectWayBack($sMode);

        if ($sMode === StripeDefinitions::MODE_TEST) {
            return self::CONNECT_MIDDLEWARE_TEST_URL . '?shop_redirect_url=' . rawurlencode($redirectUrl);
        }
        return self::CONNECT_MIDDLEWARE_LIVE_URL . '?shop_redirect_url=' . rawurlencode($redirectUrl);
    }

    /**
     * Where the Connect onboarding comes back to (STRP-187); &shp names the shop either way.
     *
     * A shop without an own domain: straight to the admin action on the main shop's URL, where the admin session lives.
     * A subshop with an own domain (sMallSSLShopURL): to StripeConnectRelayController on that domain, which passes the
     * credentials on to that domain's admin action. The way back then carries the admin session (force_admin_sid) and
     * its remote-access token (rtoken, without which OXID's cookie check takes the session for a swapped client); the
     * relay sets the cookie the admin's authorize() asks for on a domain the browser has never been on.
     */
    private function connectWayBack(string $mode): string
    {
        $config = Registry::getConfig();
        $session = Registry::getSession();
        $adminBase = (string) $config->getShopUrl(0, true);
        $ownBase = (string) $config->getSslShopUrl();
        $query = '&stoken=' . $session->getSessionChallengeToken();
        $shop = '&shop_param=' . $mode . ShopParameter::always((int) $config->getShopId());
        $sessionId = (string) $session->getId();

        if ($ownBase === '' || $sessionId === '' || $this->hostOf($ownBase) === $this->hostOf($adminBase)) {
            return $adminBase . 'admin/index.php?cl=StripeConnect&fnc=stripeFinishOnBoarding' . $query . $shop;
        }

        return $ownBase . 'index.php?cl=' . StripeConnectRelayController::CONTROLLER . $query
            . '&force_admin_sid=' . rawurlencode($sessionId)
            . '&rtoken=' . rawurlencode((string) $session->getRemoteAccessToken()) . $shop;
    }

    private function hostOf(string $url): string
    {
        return (string) parse_url($url, PHP_URL_HOST);
    }

    // -------------------------------------------------------------------------
    // Webhook registration AJAX action
    // -------------------------------------------------------------------------

    /**
     * AJAX action — registers a Stripe Connect webhook using the platform secret key.
     *
     * Called by the "Create webhooks" button on the module_config admin form (next to
     * the Webhook Endpoint field).
     * Returns a flat JSON envelope: {"success": bool, "endpointId"?: string, "message"?: string}.
     */
    public function stripeCreateWebhookEndpoint(): void
    {
        if (!Registry::getSession()->checkSessionChallenge()) {
            $this->respondJson(403, [
                'success' => false,
                'message' => $this->translate('STRIPE_WEBHOOK_SESSION_EXPIRED'),
            ]);
            return;
        }

        $moduleConfig = $this->getModuleConfig();
        $mode         = $moduleConfig->getMode();

        if ($moduleConfig->getToken() === '') {
            $this->respondJson(400, [
                'success' => false,
                'message' => $this->translate('STRIPE_WEBHOOK_API_KEY_MISSING'),
            ]);
            return;
        }

        try {
            $existingId  = $this->readOxConfigVar(WebhookEndpointKeys::endpointId($mode));
            $webhookUrl  = $moduleConfig->getWebhookUrl();
            $description = $moduleConfig->getModuleDescription();
            // The shop's own key first (every ordinary account); a Connect webhook on the
            // platform only when the account is a connected one AND the platform really
            // controls it; otherwise a message that tells the merchant what to do in the
            // Dashboard (WebhookEndpointRegistrar::registerForShop()).
            $this->rememberShopStripeAccount();
            $result      = $this->getWebhookRegistrar()->registerForShop(
                $moduleConfig->getToken(),
                $moduleConfig->getPlatformKey(),
                $webhookUrl,
                $existingId,
                $description
            );
            $this->persistEndpoint($mode, $result, $webhookUrl);
            $this->respondJson(200, [
                'success'        => true,
                'endpointId'     => $result->endpointId,
                'endpointSecret' => $result->secret,
                'webhookUrl'     => $webhookUrl,
            ]);
        } catch (WebhookRegistrationException $e) {
            $this->getWebhookLogger()->warning('Stripe webhook creation failed', [
                'throwable' => $this->getThrowableSummary()->fromThrowable($e),
                'mode'   => $mode,
            ]);
            $this->respondJson(400, ['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * AJAX action: deletes every webhook endpoint on the Stripe platform account
     * whose `url` matches THIS shop's webhook URL, then clears the locally-tracked
     * endpoint metadata.
     *
     * Endpoints pointing elsewhere (e.g. another shop sharing the same Stripe
     * key) are preserved. Used to recover from duplicates or to reset the shop's
     * webhook setup before re-creating from scratch.
     */
    public function stripeClearAllWebhookEndpoints(): void
    {
        if (!Registry::getSession()->checkSessionChallenge()) {
            $this->respondJson(403, [
                'success' => false,
                'message' => $this->translate('STRIPE_WEBHOOK_SESSION_EXPIRED'),
            ]);
            return;
        }

        $platformKey = $this->getModuleConfig()->getPlatformKey();
        if ($platformKey === '') {
            $this->respondJson(400, [
                'success' => false,
                'message' => $this->translate('STRIPE_WEBHOOK_PLATFORM_KEY_MISSING'),
            ]);
            return;
        }

        try {
            $shopWebhookUrl = $this->getModuleConfig()->getWebhookUrl();
            $deleted        = $this->getWebhookRegistrar()->clearAll($platformKey, $shopWebhookUrl);
            $this->forgetAllLocalEndpointMetadata();
            $this->respondJson(200, ['success' => true, 'deleted' => $deleted]);
        } catch (WebhookRegistrationException $e) {
            $this->getWebhookLogger()->warning('Stripe webhook clear-all failed', [
                'throwable' => $this->getThrowableSummary()->fromThrowable($e),
            ]);
            $this->respondJson(400, ['success' => false, 'message' => $e->getMessage()]);
        }
    }

    private function forgetAllLocalEndpointMetadata(): void
    {
        foreach ([StripeDefinitions::MODE_TEST, StripeDefinitions::MODE_LIVE] as $mode) {
            $this->saveOxConfigVar(WebhookEndpointKeys::endpointId($mode), '');
            $this->saveOxConfigVar(WebhookEndpointKeys::secret($mode), '');
        }
        $this->saveModuleSetting(WebhookEndpointKeys::LEGACY_URL, '');
    }

    // -------------------------------------------------------------------------
    // Template helper methods
    // -------------------------------------------------------------------------

    /**
     * Returns true when the shop has a usable webhook setup.
     *
     * "Usable" means signatures can be verified — so URL alone is not enough;
     * the signing secret must also be present (the per-mode oxconfig
     * entry set by the "Create webhooks" action).
     */
    public function stripeIsWebhookConfigured(): bool
    {
        $config     = $this->getModuleConfig();
        $mode       = $config->getMode();
        $endpointId = $this->readOxConfigVar(WebhookEndpointKeys::endpointId($mode));
        if ($endpointId !== null) {
            return true;
        }
        return $config->getWebhookEndpoint() !== '' && $config->getWebhookSecret() !== '';
    }

    /**
     * Returns true if the platform secret key is set for the current mode.
     * Used by the template to enable/disable the "Create webhooks" button.
     */
    public function stripeIsPlatformKeyConfigured(): bool
    {
        return $this->getModuleConfig()->getPlatformKey() !== '';
    }

    /**
     * Returns the URL for the "Create webhooks" button AJAX POST.
     */
    public function stripeGetCreateWebhookUrl(): string
    {
        return '?cl=module_config&fnc=stripeCreateWebhookEndpoint&stoken='
            . rawurlencode($this->getSessionChallengeToken());
    }

    /**
     * Returns the URL for the "Clear all webhooks" button AJAX POST.
     */
    public function stripeGetClearWebhooksUrl(): string
    {
        return '?cl=module_config&fnc=stripeClearAllWebhookEndpoints&stoken='
            . rawurlencode($this->getSessionChallengeToken());
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function persistEndpoint(
        string $mode,
        WebhookEndpointRegistrationResult $result,
        string $webhookUrl
    ): void {
        // Per-mode tracking in oxconfig: internal state, never surfaced in the form.
        $this->saveOxConfigVar(WebhookEndpointKeys::endpointId($mode), $result->endpointId);
        if ($result->secret !== null) {
            $this->saveOxConfigVar(WebhookEndpointKeys::secret($mode), $result->secret);
        }

        // The URL is shown in the form, so the admin sees the registered endpoint on the next reload. The secret is
        // never shown: it is kept in the per-mode key above only.
        $this->saveModuleSetting(WebhookEndpointKeys::LEGACY_URL, $webhookUrl);
    }

    /**
     * Saves a value into the module's standard ModuleSettingService storage.
     *
     * Overridable in test subclasses so unit tests do not depend on the OXID DI container.
     */
    protected function saveModuleSetting(string $key, string $value): void
    {
        $this->getModuleSettingBridge()->save($key, $value, Module::MODULE_ID);
    }

    /**
     * Returns the session challenge token.
     *
     * Overridable in test subclasses to avoid touching Registry::getSession().
     */
    protected function getSessionChallengeToken(): string
    {
        return Registry::getSession()->getSessionChallengeToken();
    }

    /**
     * Reads an internal endpoint metadata value from oxconfig.
     *
     * Stored as module-namespaced shop config so it is NOT surfaced in the
     * module_config admin form (which reads from the module settings YAML only).
     *
     * Overridable in test subclasses for unit testing without touching Registry.
     */
    protected function readOxConfigVar(string $key): ?string
    {
        // OXID's getShopConfVar() PHPDoc says @return object but the actual return
        // value is mixed (string, bool, array, or null depending on oxvartype).
        // Cast to mixed so PHPStan accepts the is_string() guard below.
        /** @var mixed $value */
        $value = Registry::getConfig()->getShopConfVar(
            $key,
            null,
            'module:' . Module::MODULE_ID,
        );

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    /**
     * Saves an internal endpoint metadata value to oxconfig.
     *
     * Uses module-namespaced shop config so it is NOT surfaced in the
     * module_config admin form.
     *
     * Overridable in test subclasses for unit testing without touching Registry.
     */
    protected function saveOxConfigVar(string $key, string $value): void
    {
        Registry::getConfig()->saveShopConfVar(
            'str',
            $key,
            $value,
            null,
            'module:' . Module::MODULE_ID,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function respondJson(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json');
        ResponseHeaders::applySecurity(static function (string $header): void {
            header($header);
        });
        echo json_encode($payload);
        $this->terminate();
    }

    /**
     * Stops further OXID page rendering after an AJAX response has been emitted.
     *
     * Without this, ShopControl appends the full admin page HTML to the JSON body and the
     * client's JSON.parse() fails. Extracted as a seam so tests can override it without exit().
     */
    protected function terminate(): void
    {
        exit;
    }

    /**
     * Resolves a lang key to its translated text in the current admin language.
     *
     * Extracted as a seam so tests can override it without depending on
     * Registry::getLang() / file-based lang resolution.
     */
    protected function translate(string $ident): string
    {
        $translated = Registry::getLang()->translateString($ident);
        return is_string($translated) ? $translated : $ident;
    }
}
