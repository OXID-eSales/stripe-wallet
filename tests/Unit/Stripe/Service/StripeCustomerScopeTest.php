<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service;

use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Service\ShopStripeAccountInterface;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScope;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScopeUnknownException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * stripe-saved-cards UC-05: a Stripe customer id is valid on one account in one mode, so that pair is the scope the
 * mapping is stored under.
 *
 * @since stripe-saved-cards v1.0.0
 */
#[CoversClass(StripeCustomerScope::class)]
final class StripeCustomerScopeTest extends TestCase
{
    public function testTheScopeIsTheAccountInLiveMode(): void
    {
        self::assertSame('acct_A:live', $this->scope('acct_A', testMode: false)->current());
    }

    public function testTheScopeIsTheAccountInTestMode(): void
    {
        self::assertSame('acct_A:test', $this->scope('acct_A', testMode: true)->current());
    }

    public function testAnUnknownAccountHasNoScope(): void
    {
        $this->expectException(StripeCustomerScopeUnknownException::class);

        $this->scope('', testMode: false)->current();
    }

    private function scope(string $accountId, bool $testMode): StripeCustomerScope
    {
        $account = $this->createMock(ShopStripeAccountInterface::class);
        $account->method('id')->willReturn($accountId);
        $config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $config->method('isTestMode')->willReturn($testMode);

        return new StripeCustomerScope($account, $config);
    }
}
