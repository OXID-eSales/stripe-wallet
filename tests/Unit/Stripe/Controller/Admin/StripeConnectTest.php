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
use OxidEsales\PaymentBase\GraphQL\Admin\Service\PaymentRightsProvider;
use OxidEsales\PaymentBase\Payment\AdminAccessDeniedException;
use OxidEsales\PaymentBase\Payment\AdminChannelInterface;
use OxidEsales\Payments\Stripe\Controller\Admin\StripeConnect;
use OxidEsales\Payments\Stripe\Service\ConnectTicketInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests `StripeConnect::stripeStartOnBoarding()` (STRP-187): an admin with the payment CONFIG right gets a one-time
 * ticket for this shop and mode and is sent to the Connect middleware; the way back is the shop's own frontend URL
 * and carries the ticket, never the admin session.
 */
#[CoversClass(StripeConnect::class)]
final class StripeConnectTest extends TestCase
{
    private const OWN_DOMAIN = 'https://own-subshop-domain.example/';
    private const TICKET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private ConnectTicketInterface&MockObject $connectTicket;
    private AdminChannelInterface&MockObject $adminChannel;
    private Session&MockObject $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectTicket = $this->createMock(ConnectTicketInterface::class);
        $this->adminChannel = $this->createMock(AdminChannelInterface::class);
        $this->session = $this->createMock(Session::class);
        $this->session->method('getId')->willReturn('sid_admin_1');
        Registry::set(Session::class, $this->session);

        $config = $this->createMock(Config::class);
        $config->method('getShopId')->willReturn(3);
        $config->method('getSslShopUrl')->willReturn(self::OWN_DOMAIN);
        Registry::set(Config::class, $config);
    }

    protected function tearDown(): void
    {
        Registry::set(Session::class, null);
        Registry::set(Config::class, null);
        parent::tearDown();
    }

    public function testTestModeIssuesATicketAndGoesToTheTestMiddleware(): void
    {
        $this->session->method('checkSessionChallenge')->willReturn(true);
        $this->connectTicket->expects($this->once())->method('issue')->with('test')->willReturn(self::TICKET);

        $controller = $this->createController('test');
        $controller->stripeStartOnBoarding();

        self::assertStringStartsWith(
            'https://dev-osm.oxid-esales.com/stripe-connect?shop_redirect_url=',
            $controller->redirectedTo
        );
        self::assertSame(
            self::OWN_DOMAIN . 'index.php?cl=StripeConnectReturn&ticket=' . self::TICKET . '&shop_param=test&shp=3',
            $this->wayBackOf($controller->redirectedTo)
        );
    }

    public function testLiveModeGoesToTheLiveMiddleware(): void
    {
        $this->session->method('checkSessionChallenge')->willReturn(true);
        $this->connectTicket->expects($this->once())->method('issue')->with('live')->willReturn(self::TICKET);

        $controller = $this->createController('live');
        $controller->stripeStartOnBoarding();

        self::assertStringStartsWith('https://osm.oxid-esales.com/stripe-connect?shop_redirect_url=', $controller->redirectedTo);
        self::assertStringContainsString('&shop_param=live&shp=3', $this->wayBackOf($controller->redirectedTo));
    }

    public function testTheAdminSessionNeverLeavesTheAdmin(): void
    {
        $this->session->method('checkSessionChallenge')->willReturn(true);
        $this->session->method('getSessionChallengeToken')->willReturn('stoken_1');
        $this->session->method('getRemoteAccessToken')->willReturn('rtok_1');
        $this->connectTicket->method('issue')->willReturn(self::TICKET);

        $controller = $this->createController('test');
        $controller->stripeStartOnBoarding();

        foreach (['sid_admin_1', 'rtok_1', 'stoken_1', 'force_', 'rtoken', 'stoken'] as $secret) {
            self::assertStringNotContainsString($secret, $controller->redirectedTo);
        }
    }

    public function testAFailedSessionChallengeIssuesNothing(): void
    {
        $this->session->method('checkSessionChallenge')->willReturn(false);
        $this->connectTicket->expects($this->never())->method('issue');

        $controller = $this->createController('test');

        self::assertFalse($controller->stripeStartOnBoarding());
        self::assertSame('', $controller->redirectedTo);
    }

    public function testWithoutTheConfigRightNothingIsIssued(): void
    {
        $this->session->method('checkSessionChallenge')->willReturn(true);
        $this->adminChannel->expects($this->once())
            ->method('requireRight')
            ->with(PaymentRightsProvider::CONFIG)
            ->willThrowException(new AdminAccessDeniedException('right_missing', 'no right'));
        $this->connectTicket->expects($this->never())->method('issue');

        $controller = $this->createController('test');
        $controller->stripeStartOnBoarding();

        self::assertSame('', $controller->redirectedTo);
        self::assertFalse($controller->getViewData()['blIsSuccess']);
    }

    public function testAnUnknownModeIssuesNothing(): void
    {
        $this->session->method('checkSessionChallenge')->willReturn(true);
        $this->connectTicket->expects($this->never())->method('issue');

        $controller = $this->createController('prod');
        $controller->stripeStartOnBoarding();

        self::assertSame('', $controller->redirectedTo);
        self::assertFalse($controller->getViewData()['blIsSuccess']);
    }

    private function wayBackOf(string $middlewareUrl): string
    {
        parse_str((string) parse_url($middlewareUrl, PHP_URL_QUERY), $query);
        self::assertIsString($query['shop_redirect_url'] ?? null);

        return $query['shop_redirect_url'];
    }

    private function createController(string $mode): TestableStripeConnect
    {
        return new TestableStripeConnect($this->connectTicket, $this->adminChannel, ['mode' => $mode]);
    }
}

/**
 * Testable subclass (module CLAUDE.md pattern): request, redirect and view are seams.
 */
final class TestableStripeConnect extends StripeConnect
{
    public string $redirectedTo = '';
    /** @var array<string, mixed> */
    public array $exposedViewData = [];

    /**
     * @param array<string, string> $request
     */
    public function __construct(
        ConnectTicketInterface $connectTicket,
        AdminChannelInterface $adminChannel,
        private readonly array $request
    ) {
        // Bypass parent::__construct() to avoid OXID admin bootstrap.
        $this->initializeCollaborators($connectTicket, $adminChannel);
    }

    protected function requestParameter(string $name): string
    {
        return $this->request[$name] ?? '';
    }

    protected function redirectTo(string $url): void
    {
        $this->redirectedTo = $url;
    }

    public function getViewConfig(): object // phpcs:ignore
    {
        return new class {
            public function getSslSelfLink(): string
            {
                return 'https://shop.example.com/admin/';
            }
        };
    }

    public function getViewData(): array
    {
        return $this->exposedViewData;
    }

    public function setViewData($aViewData = null): void
    {
        $this->exposedViewData = $aViewData ?? [];
    }
}
