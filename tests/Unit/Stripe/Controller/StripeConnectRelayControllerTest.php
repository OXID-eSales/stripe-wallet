<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Controller;

use OxidEsales\Payments\Stripe\Controller\StripeConnectRelayController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * STRP-187: the Connect way back on a subshop's own domain sets a cookie there and posts the credentials on to that
 * domain's own StripeConnect admin action - never anywhere else, never with unescaped input.
 */
#[CoversClass(StripeConnectRelayController::class)]
final class StripeConnectRelayControllerTest extends TestCase
{
    private const QUERY = [
        'stoken' => 'AB12CD34',
        'force_admin_sid' => 'sid0123abc',
        'rtoken' => 'f3a9c1d2',
        'shop_param' => 'test',
        'shp' => '3',
    ];

    public function testAPostSetsTheCookieAndPostsTheCredentialsOnToThisDomainsAdmin(): void
    {
        $relay = new TestableRelay('POST', self::QUERY, [
            'access_token' => 'sk_test_abc', 'publishable_key' => 'pk_test_def', 'shop_param' => 'test',
        ]);

        [$status, $body] = $relay->run();

        self::assertSame(200, $status);
        self::assertTrue($relay->cookieSet);
        self::assertStringContainsString(
            'action="https://own.example/admin/index.php?cl=StripeConnect&amp;fnc=stripeFinishOnBoarding'
            . '&amp;stoken=AB12CD34&amp;force_admin_sid=sid0123abc&amp;rtoken=f3a9c1d2&amp;shop_param=test&amp;shp=3"',
            $body
        );
        self::assertStringContainsString('name="access_token" value="sk_test_abc"', $body);
        self::assertStringContainsString('name="publishable_key" value="pk_test_def"', $body);
        self::assertStringContainsString('.submit()', $body);
    }

    public function testPostedValuesAreEscaped(): void
    {
        $relay = new TestableRelay('POST', self::QUERY, ['access_token' => '"><script>alert(1)</script>']);

        [, $body] = $relay->run();

        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;', $body);
    }

    public function testAGetIsRefusedAndSetsNoCookie(): void
    {
        $relay = new TestableRelay('GET', self::QUERY, []);

        [$status] = $relay->run();

        self::assertSame(405, $status);
        self::assertFalse($relay->cookieSet);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function malformedQueries(): iterable
    {
        yield 'missing session' => ['force_admin_sid', ''];
        yield 'session id with a path' => ['force_admin_sid', '../x'];
        yield 'url in the stoken' => ['stoken', 'https://evil.example/'];
        yield 'unknown mode' => ['shop_param', 'prod'];
        yield 'shop id not a number' => ['shp', '3&cl=other'];
    }

    #[DataProvider('malformedQueries')]
    public function testAMalformedWayBackIsRefusedAndSetsNoCookie(string $name, string $value): void
    {
        $relay = new TestableRelay('POST', [$name => $value] + self::QUERY, ['access_token' => 'sk_test_abc']);

        [$status, $body] = $relay->run();

        self::assertSame(400, $status);
        self::assertFalse($relay->cookieSet);
        self::assertStringNotContainsString('<form', $body);
    }
}

/**
 * Testable subclass (module CLAUDE.md pattern): request, shop URL, cookie and the end of the request are seams.
 */
final class TestableRelay extends StripeConnectRelayController
{
    public bool $cookieSet = false;

    /**
     * @param array<string, string> $query
     * @param array<string, string> $posted
     */
    public function __construct(
        private readonly string $method,
        private readonly array $query,
        private readonly array $posted
    ) {
    }

    /**
     * @return array{int, string}
     */
    public function run(): array
    {
        try {
            $this->render();
        } catch (RelayEmitted $emitted) {
            return [$emitted->statusCode, $emitted->body];
        }
        throw new RuntimeException('render() must end the request');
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

    protected function ownBaseUrl(): string
    {
        return 'https://own.example/';
    }

    protected function setRelayCookie(): void
    {
        $this->cookieSet = true;
    }

    protected function sendHeaders(): void
    {
    }

    protected function emit(int $statusCode, string $body): never
    {
        throw new RelayEmitted($statusCode, $body);
    }
}

final class RelayEmitted extends RuntimeException
{
    public function __construct(public readonly int $statusCode, public readonly string $body)
    {
        parent::__construct('emitted ' . $statusCode);
    }
}
