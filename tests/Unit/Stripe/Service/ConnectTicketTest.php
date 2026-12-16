<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service;

use OxidEsales\Payments\Stripe\GraphQL\Admin\Service\ModuleConfVarsInterface;
use OxidEsales\Payments\Stripe\Service\ConnectTicket;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * STRP-187: the Connect onboarding ticket is random, stored only as a hash, redeemable once, per mode, for an hour.
 */
#[CoversClass(ConnectTicket::class)]
final class ConnectTicketTest extends TestCase
{
    private InMemoryConfVars $confVars;
    private ConnectTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->confVars = new InMemoryConfVars();
        $this->ticket = new ConnectTicket($this->confVars);
    }

    public function testAnIssuedTicketIsRedeemedOnce(): void
    {
        $issued = $this->ticket->issue('test');

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $issued);
        self::assertTrue($this->ticket->redeem('test', $issued));
        self::assertFalse($this->ticket->redeem('test', $issued));
    }

    public function testOnlyTheHashIsStored(): void
    {
        $issued = $this->ticket->issue('live');

        $stored = $this->confVars->values['sStripeConnectTicketLive'];
        self::assertStringNotContainsString($issued, $stored);
        self::assertStringStartsWith(hash('sha256', $issued) . ':', $stored);
    }

    public function testATicketIsBoundToItsMode(): void
    {
        $issued = $this->ticket->issue('test');

        self::assertFalse($this->ticket->redeem('live', $issued));
        self::assertTrue($this->ticket->redeem('test', $issued));
    }

    public function testAWrongTicketLeavesTheIssuedOneUsable(): void
    {
        $issued = $this->ticket->issue('test');

        self::assertFalse($this->ticket->redeem('test', str_repeat('0', 64)));
        self::assertTrue($this->ticket->redeem('test', $issued));
    }

    public function testANewStartReplacesTheOlderTicket(): void
    {
        $older = $this->ticket->issue('test');
        $newer = $this->ticket->issue('test');

        self::assertNotSame($older, $newer);
        self::assertFalse($this->ticket->redeem('test', $older));
        self::assertTrue($this->ticket->redeem('test', $newer));
    }

    public function testAnExpiredTicketIsRefusedAndUsedUp(): void
    {
        $issued = $this->ticket->issue('test');
        $this->confVars->values['sStripeConnectTicketTest'] = hash('sha256', $issued) . ':' . (time() - 1);

        self::assertFalse($this->ticket->redeem('test', $issued));
        self::assertSame('', $this->confVars->values['sStripeConnectTicketTest']);
    }

    public function testNothingIssuedMeansNothingRedeems(): void
    {
        self::assertFalse($this->ticket->redeem('test', ''));
        self::assertFalse($this->ticket->redeem('test', str_repeat('a', 64)));
    }
}

final class InMemoryConfVars implements ModuleConfVarsInterface
{
    /** @var array<string, string> */
    public array $values = [];

    public function read(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    public function write(string $name, string $value): void
    {
        $this->values[$name] = $value;
    }
}
