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
use PHPUnit\Framework\TestCase;

/**
 * "Connect with Stripe" (STRP-187): the button is the admin's own start action for this shop and mode. The middleware
 * URL - with the one-time ticket in its way back - is made only when the button is pressed (StripeConnectTest), so
 * rendering the module settings issues nothing and puts nothing of the session into a foreign URL.
 */
#[CoversClass(ModuleConfiguration::class)]
final class ModuleConfigurationConnectUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $session = $this->createMock(Session::class);
        $session->method('getSessionChallengeToken')->willReturn('tok_test');
        $session->method('getId')->willReturn('sid_admin_1');
        Registry::set(Session::class, $session);

        $config = $this->createMock(Config::class);
        $config->method('getShopId')->willReturn(3);
        Registry::set(Config::class, $config);
    }

    protected function tearDown(): void
    {
        Registry::set(Session::class, null);
        Registry::set(Config::class, null);
        parent::tearDown();
    }

    public function testTheTestButtonStartsTheTestOnboardingOfThisShop(): void
    {
        self::assertSame(
            // Relative: it resolves against the admin page, on the admin session's own origin.
            'index.php?cl=StripeConnect&fnc=stripeStartOnBoarding&mode=test&stoken=tok_test&shp=3',
            (new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken')
        );
    }

    public function testTheLiveButtonStartsTheLiveOnboarding(): void
    {
        self::assertStringContainsString(
            '&mode=live&',
            (new ModuleConfiguration())->stripeGetConnectUrl('sStripeLiveToken')
        );
    }

    public function testTheButtonCarriesNoSessionId(): void
    {
        self::assertStringNotContainsString('sid_admin_1', (new ModuleConfiguration())->stripeGetConnectUrl('sStripeTestToken'));
    }
}
