<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Controller;

use OxidEsales\Eshop\Application\Controller\FrontendController;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Payments\Stripe\Adapter\Helper\ResponseHeaders;

/**
 * STRP-187: the Connect way back of a subshop with its own domain.
 *
 * The middleware POSTs the onboarding credentials here, on the subshop's domain. The admin action that stores them
 * (StripeConnect::stripeFinishOnBoarding) refuses a request that carries no cookie at all
 * (AdminController::authorize()), and a browser that has never been on this domain has none - the admin lives on the
 * main shop's URL. So this page sets a cookie on this domain and posts the same fields on to this domain's admin,
 * with the admin session (force_admin_sid) and its remote-access token (rtoken) that the way back carries.
 *
 * It grants nothing: the target is always this shop's own StripeConnect action, which checks the session, the
 * stoken and the admin's right as for any other request.
 */
class StripeConnectRelayController extends FrontendController
{
    public const CONTROLLER = 'StripeConnectRelay';
    private const COOKIE = 'oe_stripe_connect_relay';

    /** @var array<string, string> query parameter => allowed pattern */
    private const PASSED_ON = [
        'stoken' => '/^[A-Za-z0-9]{1,64}$/',
        'force_admin_sid' => '/^[A-Za-z0-9,-]{1,128}$/',
        'rtoken' => '/^[A-Za-z0-9]{1,64}$/',
        'shop_param' => '/^(test|live)$/',
        'shp' => '/^[0-9]{1,9}$/',
    ];

    private const POSTED = ['access_token', 'publishable_key', 'shop_param'];

    public function render(): string
    {
        $this->sendHeaders();
        if ($this->requestMethod() !== 'POST') {
            $this->emit(405, 'Method not allowed');
        }
        $query = $this->validQuery();
        if ($query === null) {
            $this->emit(400, 'Invalid Stripe Connect return');
        }

        $this->setRelayCookie();
        $this->emit(200, $this->relayPage($this->targetUrl($query)));
    }

    /**
     * @param array<string, string> $query
     */
    public function targetUrl(array $query): string
    {
        return $this->ownBaseUrl() . 'admin/index.php?cl=StripeConnect&fnc=stripeFinishOnBoarding&'
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array<string, string>|null the query parameters passed on, in their fixed order; null when one is
     *                                    missing or malformed
     */
    public function validQuery(): ?array
    {
        $query = [];
        foreach (self::PASSED_ON as $name => $pattern) {
            $value = $this->queryParameter($name);
            if (preg_match($pattern, $value) !== 1) {
                return null;
            }
            $query[$name] = $value;
        }

        return $query;
    }

    public function relayPage(string $targetUrl): string
    {
        $fields = '';
        foreach (self::POSTED as $name) {
            $value = $this->escape($this->postedParameter($name));
            $fields .= '<input type="hidden" name="' . $name . '" value="' . $value . '">';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<title>Stripe Connect</title></head><body>'
            . '<form id="stripe-connect-relay" method="POST" action="' . $this->escape($targetUrl) . '">' . $fields
            . '<noscript><button type="submit">Continue</button></noscript></form>'
            . '<script>document.getElementById("stripe-connect-relay").submit();</script>'
            . '</body></html>';
    }

    /**
     * Protected seam: the HTTP method of the request.
     */
    protected function requestMethod(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    /**
     * Protected seam: a query parameter, raw (validated against PASSED_ON by the caller).
     */
    protected function queryParameter(string $name): string
    {
        $value = $_GET[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Protected seam: a posted field, raw (escaped on output, validated by StripeConnect).
     */
    protected function postedParameter(string $name): string
    {
        $value = $_POST[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Protected seam: this shop's own base URL (the subshop's domain the request came in on).
     */
    protected function ownBaseUrl(): string
    {
        return (string) Registry::getConfig()->getSslShopUrl();
    }

    /**
     * Protected seam: any cookie on this domain lets the admin's authorize() pass; it carries nothing.
     */
    protected function setRelayCookie(): void
    {
        Registry::getUtilsServer()->setOxCookie(self::COOKIE, '1', time() + 300, '/');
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
