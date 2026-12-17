<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service;

use OxidEsales\Payments\Stripe\Service\SavedCardsSettingMigration;
use OxidEsales\Payments\Stripe\Tests\Unit\Stripe\GraphQL\Admin\Support\InMemoryConfVars;
use OxidEsales\Payments\Stripe\Tests\Unit\Stripe\GraphQL\Admin\Support\InMemoryModuleSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * stripe-saved-cards UC-01 AC-04/AC-05: a shop that had the e-mail setting on keeps offering "save card" after the
 * update; the carry-over runs once per shop and never overrides what the merchant chose afterwards.
 *
 * @since stripe-saved-cards v1.0.0
 */
#[CoversClass(SavedCardsSettingMigration::class)]
final class SavedCardsSettingMigrationTest extends TestCase
{
    private InMemoryModuleSettings $settings;
    private InMemoryConfVars $vars;

    protected function setUp(): void
    {
        $this->settings = new InMemoryModuleSettings();
        $this->vars = new InMemoryConfVars();
    }

    public function testAShopWithTheEmailSettingOnKeepsOfferingSavedCards(): void
    {
        $this->settings->values = [
            'blStripeProvideCustomerEmailAddress' => true,
            'blStripeSavedCards' => false,
            'sStripeLiveToken' => 'a configured live key',
        ];

        $this->migration()->migrate();

        self::assertTrue($this->settings->getBoolean('blStripeSavedCards', 'x'));
        self::assertSame('1', $this->vars->read(SavedCardsSettingMigration::MARKER));
    }

    public function testAShopWithOnlyATestKeyAlsoKeepsOfferingSavedCards(): void
    {
        $this->settings->values = [
            'blStripeProvideCustomerEmailAddress' => true,
            'blStripeSavedCards' => false,
            'sStripeTestToken' => 'a configured test key',
        ];

        $this->migration()->migrate();

        self::assertTrue($this->settings->getBoolean('blStripeSavedCards', 'x'));
    }

    /**
     * The e-mail setting is on by default since STRP-188 (prefill): a fresh install has it on without the merchant
     * ever offering "save card", so its first activation (no Stripe key yet) must not switch saved cards on.
     */
    public function testAFreshInstallWithoutAStripeKeyGetsNoSavedCards(): void
    {
        $this->settings->values = ['blStripeProvideCustomerEmailAddress' => true, 'blStripeSavedCards' => false];

        $this->migration()->migrate();

        self::assertFalse($this->settings->getBoolean('blStripeSavedCards', 'x'));
        self::assertSame('1', $this->vars->read(SavedCardsSettingMigration::MARKER));
    }

    public function testAShopWithTheEmailSettingOffIsLeftAsItIs(): void
    {
        $this->settings->values = ['blStripeProvideCustomerEmailAddress' => false, 'blStripeSavedCards' => false];

        $this->migration()->migrate();

        self::assertFalse($this->settings->getBoolean('blStripeSavedCards', 'x'));
        self::assertSame('1', $this->vars->read(SavedCardsSettingMigration::MARKER));
    }

    public function testTheMerchantsLaterChoiceIsNeverOverwritten(): void
    {
        $this->settings->values = ['blStripeProvideCustomerEmailAddress' => true, 'blStripeSavedCards' => false];
        $this->vars->write(SavedCardsSettingMigration::MARKER, '1');

        $this->migration()->migrate();

        self::assertFalse($this->settings->getBoolean('blStripeSavedCards', 'x'));
    }

    private function migration(): SavedCardsSettingMigration
    {
        return new SavedCardsSettingMigration($this->settings, $this->vars, new NullLogger());
    }
}
