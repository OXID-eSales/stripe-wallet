<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Controller;

use OxidEsales\Eshop\Application\Controller\FrontendController;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Bridge\ModuleSettingBridgeInterface;
use OxidEsales\Payments\Stripe\Adapter\Helper\ResponseHeaders;
use OxidEsales\Payments\Stripe\Core\ConnectOnboarding;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;
use OxidEsales\Payments\Stripe\Module;
use OxidEsales\Payments\Stripe\Service\ConnectTicketInterface;

/**
 * STRP-187: the way back of a "Connect with Stripe" onboarding, on the shop's own frontend URL (&shp names the shop).
 *
 * The middleware POSTs the credentials here. They are stored only against the one-time ticket the admin's start
 * issued for this shop and mode (ConnectOnboarding) - no admin session travels through the middleware, so the way
 * back works on any of the shop's domains and its URL is worth one unused, short-lived ticket at most.
 */
class StripeConnectReturnController extends FrontendController
{
    public function render(): string
    {
        $this->sendHeaders();
        if ($this->requestMethod() !== 'POST') {
            $this->emit(405, $this->resultPage(false));
        }

        $mode = $this->queryParameter('shop_param');
        $secretKey = $this->postedParameter('access_token');
        $publishableKey = $this->postedParameter('publishable_key');
        if (
            !ConnectOnboarding::isTicket($this->queryParameter('ticket'))
            || !ConnectOnboarding::areCredentialsOfMode($mode, $secretKey, $publishableKey)
        ) {
            $this->emit(400, $this->resultPage(false));
        }
        if (!$this->connectTicket()->redeem($mode, $this->queryParameter('ticket'))) {
            $this->emit(403, $this->resultPage(false));
        }

        $this->saveCredentials($mode, $secretKey, $publishableKey);
        $this->emit(200, $this->resultPage(true));
    }

    public function resultPage(bool $isSuccess): string
    {
        $message = $this->escape($this->translate($isSuccess ? 'STRIPE_CONNECT_SUCCESS' : 'STRIPE_CONNECT_ERROR'));

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<title>Stripe Connect</title></head><body>'
            . '<p class="stripe-connect-' . ($isSuccess ? 'success' : 'error') . '">' . $message . '</p>'
            . '</body></html>';
    }

    private function saveCredentials(string $mode, string $secretKey, string $publishableKey): void
    {
        $isLive = $mode === StripeDefinitions::MODE_LIVE;
        $settings = $this->moduleSettings();
        $settings->save($isLive ? 'sStripeLiveToken' : 'sStripeTestToken', $secretKey, Module::MODULE_ID);
        $settings->save($isLive ? 'sStripeLivePk' : 'sStripeTestPk', $publishableKey, Module::MODULE_ID);
    }

    /**
     * Protected seam: the HTTP method of the request.
     */
    protected function requestMethod(): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';

        return is_string($method) ? strtoupper($method) : '';
    }

    /**
     * Protected seam: a query parameter, raw (validated by the caller).
     */
    protected function queryParameter(string $name): string
    {
        $value = $_GET[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Protected seam: a field of the POST body (a key in the query string is never taken, VR-24 H4).
     */
    protected function postedParameter(string $name): string
    {
        $value = $_POST[$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    protected function connectTicket(): ConnectTicketInterface
    {
        $ticket = ContainerFactory::getInstance()->getContainer()->get(ConnectTicketInterface::class);
        assert($ticket instanceof ConnectTicketInterface);

        return $ticket;
    }

    protected function moduleSettings(): ModuleSettingBridgeInterface
    {
        $settings = ContainerFactory::getInstance()->getContainer()->get(ModuleSettingBridgeInterface::class);
        assert($settings instanceof ModuleSettingBridgeInterface);

        return $settings;
    }

    protected function translate(string $ident): string
    {
        $text = Registry::getLang()->translateString($ident);

        return is_string($text) ? $text : $ident;
    }

    protected function sendHeaders(): void
    {
        $utils = Registry::getUtils();
        $utils->setHeader('Content-Type: text/html; charset=utf-8');
        $utils->setHeader('Cache-Control: no-store');
        $utils->setHeader('Referrer-Policy: no-referrer');
        ResponseHeaders::applySecurity(static function (string $header) use ($utils): void {
            $utils->setHeader($header);
        });
    }

    /**
     * Protected seam: the end of the request.
     */
    protected function emit(int $statusCode, string $body): never
    {
        http_response_code($statusCode);
        echo $body;
        exit;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
