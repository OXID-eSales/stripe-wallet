<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Controller;

use OxidEsales\EshopCommunity\Internal\Framework\Module\Configuration\Bridge\ModuleSettingBridgeInterface;
use OxidEsales\Payments\Stripe\Controller\StripeConnectReturnController;
use OxidEsales\Payments\Stripe\Service\ConnectTicketInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * STRP-187: the Connect way back stores the posted keys only against this shop's one-time ticket for the mode, and
 * only keys of that mode.
 */
#[CoversClass(StripeConnectReturnController::class)]
final class StripeConnectReturnControllerTest extends TestCase
{
    private const TICKET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const QUERY = ['ticket' => self::TICKET, 'shop_param' => 'test', 'shp' => '3'];
    private const POSTED = ['access_token' => 'sk_test_abc', 'publishable_key' => 'pk_test_def', 'shop_param' => 'test'];

    private ConnectTicketInterface&MockObject $ticket;
    private ModuleSettingBridgeInterface&MockObject $settings;
    /** @var array<string, string> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ticket = $this->createMock(ConnectTicketInterface::class);
        $this->settings = $this->createMock(ModuleSettingBridgeInterface::class);
        $this->settings->method('save')->willReturnCallback(function (string $name, mixed $value): void {
            $this->saved[$name] = (string) $value;
        });
    }

    public function testAValidTicketStoresTheKeysOfItsMode(): void
    {
        $this->ticket->expects($this->once())->method('redeem')->with('test', self::TICKET)->willReturn(true);

        [$status, $body] = $this->returnOf('POST', self::QUERY, self::POSTED);

        self::assertSame(200, $status);
        self::assertSame(['sStripeTestToken' => 'sk_test_abc', 'sStripeTestPk' => 'pk_test_def'], $this->saved);
        self::assertStringContainsString('STRIPE_CONNECT_SUCCESS', $body);
    }

    public function testLiveKeysGoToTheLiveSettings(): void
    {
        $this->ticket->method('redeem')->with('live', self::TICKET)->willReturn(true);

        $this->returnOf(
            'POST',
            ['shop_param' => 'live'] + self::QUERY,
            ['access_token' => 'rk_live_abc', 'publishable_key' => 'pk_live_def']
        );

        self::assertSame(['sStripeLiveToken' => 'rk_live_abc', 'sStripeLivePk' => 'pk_live_def'], $this->saved);
    }

    public function testAnUnknownUsedOrExpiredTicketStoresNothing(): void
    {
        $this->ticket->method('redeem')->willReturn(false);

        [$status, $body] = $this->returnOf('POST', self::QUERY, self::POSTED);

        self::assertSame(403, $status);
        self::assertSame([], $this->saved);
        self::assertStringContainsString('STRIPE_CONNECT_ERROR', $body);
    }

    public function testAGetIsRefused(): void
    {
        $this->ticket->expects($this->never())->method('redeem');

        [$status] = $this->returnOf('GET', self::QUERY, []);

        self::assertSame(405, $status);
        self::assertSame([], $this->saved);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function refusedReturns(): iterable
    {
        yield 'no ticket' => [['ticket' => ''] + self::QUERY, self::POSTED];
        yield 'ticket not hex' => [['ticket' => str_repeat('z', 64)] + self::QUERY, self::POSTED];
        yield 'short ticket' => [['ticket' => 'abc123'] + self::QUERY, self::POSTED];
        yield 'unknown mode' => [['shop_param' => 'prod'] + self::QUERY, self::POSTED];
        yield 'live key on a test ticket' => [self::QUERY, ['access_token' => 'sk_live_abc'] + self::POSTED];
        yield 'webhook secret as key' => [self::QUERY, ['access_token' => 'whsec_abc'] + self::POSTED];
        yield 'no publishable key' => [self::QUERY, ['publishable_key' => ''] + self::POSTED];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $posted
     */
    #[DataProvider('refusedReturns')]
    public function testAMalformedReturnIsRefusedWithoutTouchingTheTicket(array $query, array $posted): void
    {
        $this->ticket->expects($this->never())->method('redeem');

        [$status] = $this->returnOf('POST', $query, $posted);

        self::assertSame(400, $status);
        self::assertSame([], $this->saved);
    }

    public function testTheMessageIsEscaped(): void
    {
        $page = (new TestableConnectReturn('POST', [], [], $this->ticket, $this->settings, '<b>"x"</b>'))
            ->resultPage(true);

        self::assertStringNotContainsString('<b>', $page);
        self::assertStringContainsString('&lt;b&gt;&quot;x&quot;', $page);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $posted
     * @return array{int, string}
     */
    private function returnOf(string $method, array $query, array $posted): array
    {
        $controller = new TestableConnectReturn($method, $query, $posted, $this->ticket, $this->settings, null);
        try {
            $controller->render();
        } catch (ReturnEmitted $emitted) {
            return [$emitted->statusCode, $emitted->body];
        }
        throw new RuntimeException('render() must end the request');
    }
}

/**
 * Testable subclass (module CLAUDE.md pattern): request, container services, language and the end of the request
 * are seams.
 */
final class TestableConnectReturn extends StripeConnectReturnController
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $posted
     */
    public function __construct(
        private readonly string $method,
        private readonly array $query,
        private readonly array $posted,
        private readonly ConnectTicketInterface $ticket,
        private readonly ModuleSettingBridgeInterface $settings,
        private readonly ?string $translation
    ) {
    }

    protected function requestMethod(): string
    {
        return $this->method;
    }

    protected function queryParameter(string $name): string
    {
        return $this->query[$name] ?? '';
    }

    protected function postedParameter(string $name): string
    {
        return $this->posted[$name] ?? '';
    }

    protected function connectTicket(): ConnectTicketInterface
    {
        return $this->ticket;
    }

    protected function moduleSettings(): ModuleSettingBridgeInterface
    {
        return $this->settings;
    }

    protected function translate(string $ident): string
    {
        return $this->translation ?? $ident;
    }

    protected function sendHeaders(): void
    {
    }

    protected function emit(int $statusCode, string $body): never
    {
        throw new ReturnEmitted($statusCode, $body);
    }
}

final class ReturnEmitted extends RuntimeException
{
    public function __construct(public readonly int $statusCode, public readonly string $body)
    {
        parent::__construct('emitted ' . $statusCode);
    }
}
