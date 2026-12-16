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
 * The way back (StripeConnect::stripeFinishOnBoarding) is an admin POST that needs the admin session, and the EE admin
 * lives on the main shop's URL only. A way back to another domain therefore carries the session (force_admin_sid):
 * without it the subshop's domain answers with the admin login page and stores nothing (measured 2026-12-16 on a
 * five-shop EE). The session id is added only when the way back leaves the admin's origin.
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
    }

    public function testASubshopWithAnOwnDomainReturnsToThatDomainWithTheAdminSession(): void
    {
        $this->shop(3, self::OWN_DOMAIN);

        $redirect = $this->redirectOf((new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken'));

        self::assertStringStartsWith(
            self::OWN_DOMAIN . 'admin/index.php?cl=StripeConnect&fnc=stripeFinishOnBoarding',
            $redirect
        );
        self::assertStringContainsString('&force_admin_sid=sid_admin_1', $redirect);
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
        self::assertStringStartsWith(self::OWN_DOMAIN . 'admin/index.php', $redirect);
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
