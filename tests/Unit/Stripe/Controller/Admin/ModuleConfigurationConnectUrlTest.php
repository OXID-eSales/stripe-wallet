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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Guard: "Connect with Stripe" brings the admin back to the ADMIN's origin and names the shop with &shp.
 *
 * The way back (StripeConnect::stripeFinishOnBoarding) is a POST that needs the admin session. The EE admin lives on
 * one origin - the main shop's sShopURL; a login on any subshop domain redirects there - so the valid session exists
 * only on that origin. A way back to a subshop's own domain (sMallSSLShopURL) arrives without a session and lands on
 * the admin login page: measured 2026-12-16 on a five-shop EE (STRP-187), shops with an own domain stored nothing,
 * while the admin origin + &shp=N stored the credentials in shop N for every shop. Do not "fix" this towards the
 * subshop's domain.
 */
#[CoversClass(ModuleConfiguration::class)]
final class ModuleConfigurationConnectUrlTest extends TestCase
{
    private Config&MockObject $config;

    protected function setUp(): void
    {
        parent::setUp();
        $session = $this->createMock(Session::class);
        $session->method('getSessionChallengeToken')->willReturn('tok_test');
        Registry::set(Session::class, $session);

        $this->config = $this->createMock(Config::class);
        // The admin flavour answers the main shop's base URL - the origin the admin session lives on.
        $this->config->method('getShopUrl')->willReturnCallback(
            static fn ($lang = null, $admin = null): string => $admin ? 'http://admin.example/' : 'https://storefront.example/'
        );
        // A subshop's own domain: must NOT be the way back.
        $this->config->method('getSslShopUrl')->willReturn('https://own-subshop-domain.example/');
        Registry::set(Config::class, $this->config);
    }

    protected function tearDown(): void
    {
        Registry::set(Session::class, null);
        Registry::set(Config::class, null);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function shops(): iterable
    {
        yield 'main shop' => [1];
        yield 'subshop with an own domain' => [3];
        yield 'subshop without an own domain' => [5];
    }

    #[DataProvider('shops')]
    public function testTheWayBackIsTheAdminOriginAndNamesTheShop(int $shopId): void
    {
        $this->config->method('getShopId')->willReturn($shopId);

        $redirect = $this->redirectOf((new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken'));

        self::assertStringStartsWith(
            'http://admin.example/admin/index.php?cl=StripeConnect&fnc=stripeFinishOnBoarding',
            $redirect
        );
        self::assertStringNotContainsString('own-subshop-domain.example', $redirect);
        self::assertStringContainsString('&shop_param=test', $redirect);
        self::assertStringEndsWith('&shp=' . $shopId, $redirect);
    }

    public function testTestModeUsesTheTestMiddleware(): void
    {
        $this->config->method('getShopId')->willReturn(3);

        $url = (new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken');

        // dev-osm is the test middleware; stripe-middleware-test.oxid-esales.com answers 404 (STRP-187, 2026-12-16).
        self::assertStringStartsWith('https://dev-osm.oxid-esales.com/stripe-connect?shop_redirect_url=', $url);
    }

    public function testLiveModeUsesTheLiveMiddlewareWithTheSameWayBack(): void
    {
        $this->config->method('getShopId')->willReturn(3);

        $url = (new ModuleConfiguration())->stripeGetConnectUrl('sStripeLiveToken');

        self::assertStringStartsWith('https://osm.oxid-esales.com/stripe-connect?shop_redirect_url=', $url);
        $redirect = $this->redirectOf($url);
        self::assertStringStartsWith('http://admin.example/admin/index.php', $redirect);
        self::assertStringContainsString('&shop_param=live', $redirect);
        self::assertStringEndsWith('&shp=3', $redirect);
    }

    private function redirectOf(string $connectUrl): string
    {
        parse_str((string) parse_url($connectUrl, PHP_URL_QUERY), $query);
        self::assertIsString($query['shop_redirect_url'] ?? null);

        return $query['shop_redirect_url'];
    }
}
