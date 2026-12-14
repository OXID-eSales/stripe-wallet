<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Webhook;

use OxidEsales\PaymentBase\Adapter\ShopAdapterInterface;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\Webhook\WebhookEvent;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Service\ShopStripeAccountInterface;
use OxidEsales\Payments\Stripe\Webhook\ShopWebhookOriginPolicy;
use OxidEsales\Payments\Stripe\Webhook\StripeEventEnvelope;
use OxidEsales\Payments\Stripe\Webhook\StripeWebhookEventParser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * VR-23 T3 (S-2): the platform endpoint receives the events of every connected account, live and test. An event that
 * is not this shop's - another merchant's account, the other mode - must not reach a contract: a connected merchant
 * can put any contract id into the metadata of its own PaymentIntent.
 */
final class ShopWebhookOriginPolicyTest extends TestCase
{
    private ModuleConfigurationServiceInterface&MockObject $config;
    private ShopStripeAccountInterface&MockObject $shopAccount;
    private ContractRepositoryInterface&MockObject $contracts;
    private ShopAdapterInterface&MockObject $shop;

    protected function setUp(): void
    {
        $this->config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $this->shopAccount = $this->createMock(ShopStripeAccountInterface::class);
        $this->contracts = $this->createMock(ContractRepositoryInterface::class);
        $this->shop = $this->createMock(ShopAdapterInterface::class);
        $this->shop->method('getShopId')->willReturn('2');
    }

    public function testAnEventOfTheShopsOwnAccountInTheShopsModeIsAccepted(): void
    {
        $this->config->method('isTestMode')->willReturn(true);
        $this->shopAccount->method('id')->willReturn('acct_shop');

        self::assertNull($this->policy()->refusalFor($this->event('acct_shop', livemode: false)));
    }

    public function testAnEventOfAnotherConnectedAccountIsRefused(): void
    {
        $this->config->method('isTestMode')->willReturn(false);
        $this->shopAccount->method('id')->willReturn('acct_shop');

        self::assertSame('ignored_foreign_account', $this->policy()->refusalFor($this->event('acct_other', livemode: true)));
    }

    public function testAnEventOfTheOtherModeIsRefused(): void
    {
        $this->config->method('isTestMode')->willReturn(true);
        $this->shopAccount->method('id')->willReturn('acct_shop');

        self::assertSame('ignored_livemode_mismatch', $this->policy()->refusalFor($this->event('acct_shop', livemode: true)));
    }

    public function testAnEventWithoutAnAccountIsThePlatformsOwnAndNeedsNoAccountLookup(): void
    {
        $this->config->method('isTestMode')->willReturn(false);
        $this->shopAccount->expects($this->never())->method('id');

        self::assertNull($this->policy()->refusalFor($this->event(null, livemode: true)));
    }

    public function testAnEventWithoutAnEnvelopeIsNotJudged(): void
    {
        $this->config->expects($this->never())->method('isTestMode');

        self::assertNull($this->policy()->refusalFor(new WebhookEvent('evt_1', 'charge.refunded', ['object' => []], 0)));
    }

    /**
     * STRP-187: subshops 1 and 2 share one Stripe account. The event of shop 1's contract reaches shop 2's endpoint
     * too; shop 2 must leave it alone, or it would claim the event and shop 1 would find it "Already processed".
     */
    public function testAnEventOfAContractMadeInAnotherShopIsRefused(): void
    {
        $this->ownModeAndAccount();
        $this->contracts->method('findById')->with('contract_1')->willReturn($this->contractOfShop(1));

        self::assertSame('ignored_foreign_shop', $this->policy()->refusalFor($this->event(
            'acct_shared',
            livemode: true,
            object: ['id' => 'cs_1', 'metadata' => ['contract_id' => 'contract_1']],
            type: 'checkout.session.completed'
        )));
    }

    public function testAnEventOfAContractMadeInThisShopIsAccepted(): void
    {
        $this->ownModeAndAccount();
        $this->contracts->method('findById')->willReturn($this->contractOfShop(2));

        self::assertNull($this->policy()->refusalFor($this->event(
            'acct_shared',
            livemode: true,
            object: ['id' => 'pi_1', 'metadata' => ['contract_id' => 'contract_2', 'shop_id' => '1']]
        )));
    }

    public function testAChargeIsJudgedByTheContractOfItsPaymentIntent(): void
    {
        $this->ownModeAndAccount();
        $this->contracts->method('findByProviderOrderId')->willReturnCallback(
            fn (string $id): ?PaymentContractInterface => $id === 'pi_of_shop_1' ? $this->contractOfShop(1) : null
        );

        self::assertSame('ignored_foreign_shop', $this->policy()->refusalFor($this->event(
            null,
            livemode: true,
            object: ['id' => 'ch_1', 'payment_intent' => 'pi_of_shop_1']
        )));
    }

    public function testWithoutAContractTheMetadataShopIdDecides(): void
    {
        $this->ownModeAndAccount();
        $this->contracts->method('findById')->willReturn(null);
        $this->contracts->method('findByProviderOrderId')->willReturn(null);

        $policy = $this->policy();

        self::assertSame('ignored_foreign_shop', $policy->refusalFor($this->event(
            null,
            livemode: true,
            object: ['id' => 'cs_x', 'metadata' => ['shop_id' => '3']]
        )));
        self::assertNull($policy->refusalFor($this->event(
            null,
            livemode: true,
            object: ['id' => 'cs_y', 'metadata' => ['shop_id' => '2']]
        )));
    }

    public function testAnEventThatNamesNoShopIsJudgedByModeAndAccountOnly(): void
    {
        $this->ownModeAndAccount();
        $this->contracts->method('findById')->willReturn(null);
        $this->contracts->method('findByProviderOrderId')->willReturn(null);

        self::assertNull($this->policy()->refusalFor($this->event(null, livemode: true, object: ['id' => 'ch_unknown'])));
    }

    public function testAnEventOfAnotherAccountIsRefusedWithoutAContractLookup(): void
    {
        $this->ownModeAndAccount();
        $this->contracts->expects($this->never())->method('findById');
        $this->contracts->expects($this->never())->method('findByProviderOrderId');

        self::assertSame('ignored_foreign_account', $this->policy()->refusalFor($this->event(
            'acct_other',
            livemode: true,
            object: ['id' => 'pi_1', 'metadata' => ['contract_id' => 'contract_1']]
        )));
    }

    private function policy(): ShopWebhookOriginPolicy
    {
        return new ShopWebhookOriginPolicy($this->config, $this->shopAccount, $this->contracts, $this->shop, new StripeWebhookEventParser());
    }

    /**
     * @param array<string, mixed> $object
     */
    private function event(?string $account, bool $livemode, array $object = [], string $type = 'charge.refunded'): WebhookEvent
    {
        return new WebhookEvent('evt_1', $type, StripeEventEnvelope::into(['object' => $object], $account, $livemode), 0);
    }

    private function contractOfShop(int $shopId): PaymentContractInterface
    {
        $contract = $this->createMock(PaymentContractInterface::class);
        $contract->method('getShopId')->willReturn($shopId);

        return $contract;
    }

    private function ownModeAndAccount(): void
    {
        $this->config->method('isTestMode')->willReturn(false);
        $this->shopAccount->method('id')->willReturn('acct_shared');
    }
}
