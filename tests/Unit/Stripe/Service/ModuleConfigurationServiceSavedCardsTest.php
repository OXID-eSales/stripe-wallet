<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service;

use OxidEsales\Payments\Stripe\Service\ModuleConfigurationService;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

/**
 * stripe-saved-cards UC-01: "Saved cards" is its own setting, independent of sending the customer e-mail.
 *
 * @since stripe-saved-cards v1.0.0
 */
#[CoversMethod(ModuleConfigurationService::class, 'areSavedCardsEnabled')]
final class ModuleConfigurationServiceSavedCardsTest extends TestCase
{
    public function testSavedCardsAreOffByDefault(): void
    {
        self::assertFalse($this->service([])->areSavedCardsEnabled());
    }

    public function testSavedCardsWithoutTheEmailSettingAreOn(): void
    {
        $service = $this->service(['blStripeSavedCards' => '1', 'blStripeProvideCustomerEmailAddress' => '0']);

        self::assertTrue($service->areSavedCardsEnabled());
        self::assertFalse($service->shouldProvideCustomerEmail());
    }

    public function testTheEmailSettingAloneDoesNotTurnSavedCardsOn(): void
    {
        $service = $this->service(['blStripeSavedCards' => '0', 'blStripeProvideCustomerEmailAddress' => '1']);

        self::assertFalse($service->areSavedCardsEnabled());
        self::assertTrue($service->shouldProvideCustomerEmail());
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function service(array $settings): ModuleConfigurationService
    {
        return new class ($settings) extends ModuleConfigurationService {
            /** @param array<string, mixed> $testSettings */
            public function __construct(private readonly array $testSettings)
            {
                // Skip parent constructor — avoids OXID framework dependencies.
            }

            public function get(string $name): mixed
            {
                return $this->testSettings[$name] ?? '';
            }

            protected function readOxConfigVar(string $key): string
            {
                return '';
            }
        };
    }
}
