<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Controller\Admin;

use OxidEsales\Eshop\Core\Config;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\Session;
use OxidEsales\Payments\Stripe\Controller\Admin\ModuleConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * "Connect with Stripe" (STRP-187, EE multishop): a subshop with its own domain gets the onboarding back on that
 * domain, a shop without one on the main shop's URL; &shp names the shop either way.
 *
 * The admin action that stores the credentials (StripeConnect::stripeFinishOnBoarding) needs the admin session, which
 * lives on the main shop's URL only, and refuses a request without any cookie. A subshop's own domain therefore gets
 * the way back through StripeConnectRelayController, with the admin session (force_admin_sid) and its remote-access
 * token (rtoken); the relay sets a cookie there and posts on to that domain's admin. Measured 2026-12-16 on a
 * five-shop EE: without the relay, a browser that never visited the subshop's domain lands on the login page.
 */
#[CoversClass(ModuleConfiguration::class)]
final class ModuleConfigurationConnectUrlTest extends TestCase
{
    private const MAIN = 'https://main.example/';
    private const OWN_DOMAIN = 'https://own-subshop-domain.example/';

    protected function setUp(): void
    {
        parent::setUp();
        $session = $this->createMock(Session::class);
        $session->method('getSessionChallengeToken')->willReturn('tok_test');
        $session->method('getForcedName')->willReturn('force_admin_sid');
        $session->method('getId')->willReturn('sid_admin_1');
        $session->method('getRemoteAccessToken')->willReturn('rtok_1');
        Registry::set(Session::class, $session);
    }

    protected function tearDown(): void
    {
        Registry::set(Session::class, null);
        Registry::set(Config::class, null);
        parent::tearDown();
    }

    public function testAShopWithoutAnOwnDomainReturnsToTheMainShopAndNamesItself(): void
    {
        // Without sMallSSLShopURL the shop's SSL URL is the main shop's.
        $this->shop(5, self::MAIN);

        $redirect = $this->redirectOf((new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken'));

        self::assertStringStartsWith(
            self::MAIN . 'admin/index.php?cl=StripeConnect&fnc=stripeFinishOnBoarding',
            $redirect
        );
        self::assertStringContainsString('&shop_param=test', $redirect);
        self::assertStringEndsWith('&shp=5', $redirect);
    }

    public function testTheAdminSessionStaysOutOfTheUrlOnTheAdminsOwnOrigin(): void
    {
        $this->shop(1, self::MAIN);

        $redirect = $this->redirectOf((new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken'));

        self::assertStringNotContainsString('force_admin_sid', $redirect);
        self::assertStringNotContainsString('sid_admin_1', $redirect);
        self::assertStringNotContainsString('rtoken', $redirect);
    }

    public function testASubshopWithAnOwnDomainReturnsToThatDomainsRelayWithTheAdminSession(): void
    {
        $this->shop(3, self::OWN_DOMAIN);

        $redirect = $this->redirectOf((new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken'));

        self::assertStringStartsWith(self::OWN_DOMAIN . 'index.php?cl=StripeConnectRelay&stoken=tok_test', $redirect);
        self::assertStringContainsString('&force_admin_sid=sid_admin_1&rtoken=rtok_1', $redirect);
        self::assertStringEndsWith('&shp=3', $redirect);
    }

    public function testNoSessionMeansNoSessionParameter(): void
    {
        $session = $this->createMock(Session::class);
        $session->method('getSessionChallengeToken')->willReturn('tok_test');
        $session->method('getForcedName')->willReturn('force_sid');
        $session->method('getId')->willReturn('');
        Registry::set(Session::class, $session);
        $this->shop(3, self::OWN_DOMAIN);

        $redirect = $this->redirectOf((new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken'));

        // No session to carry: the plain admin way back, never a relay URL with an empty session.
        self::assertStringStartsWith(self::MAIN . 'admin/index.php?cl=StripeConnect', $redirect);
        self::assertStringNotContainsString('force_', $redirect);
        self::assertStringEndsWith('&shp=3', $redirect);
    }

    public function testTestModeUsesTheTestMiddleware(): void
    {
        $this->shop(3, self::OWN_DOMAIN);

        $url = (new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken');

        // dev-osm is the test middleware; stripe-middleware-test.oxid-esales.com answers 404 (STRP-187, 2026-12-16).
        self::assertStringStartsWith('https://dev-osm.oxid-esales.com/stripe-connect?shop_redirect_url=', $url);
    }

    public function testLiveModeUsesTheLiveMiddlewareWithTheSameWayBack(): void
    {
        $this->shop(3, self::OWN_DOMAIN);

        $url = (new ModuleConfiguration())->stripeGetConnectUrl('sStripeLiveToken');

        self::assertStringStartsWith('https://osm.oxid-esales.com/stripe-connect?shop_redirect_url=', $url);
        $redirect = $this->redirectOf($url);
        self::assertStringStartsWith(self::OWN_DOMAIN . 'index.php?cl=StripeConnectRelay', $redirect);
        self::assertStringContainsString('&shop_param=live', $redirect);
        self::assertStringEndsWith('&shp=3', $redirect);
    }

    private function shop(int $shopId, string $sslShopUrl): void
    {
        /** @var Config&MockObject $config */
        $config = $this->createMock(Config::class);
        $config->method('getShopId')->willReturn($shopId);
        // The admin flavour answers the main shop's URL - the origin the admin session lives on.
        $config->method('getShopUrl')->willReturn(self::MAIN);
        $config->method('getSslShopUrl')->willReturn($sslShopUrl);
        Registry::set(Config::class, $config);
    }

    private function redirectOf(string $connectUrl): string
    {
        parse_str((string) parse_url($connectUrl, PHP_URL_QUERY), $query);
        self::assertIsString($query['shop_redirect_url'] ?? null);

        return $query['shop_redirect_url'];
    }
}
