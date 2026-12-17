<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\GraphQL\Admin\Service;

use OxidEsales\Payments\Stripe\GraphQL\Admin\Service\OxidStripeWebhookState;
use OxidEsales\Payments\Stripe\Tests\Unit\Stripe\GraphQL\Admin\Support\InMemoryConfVars;
use PHPUnit\Framework\TestCase;

final class OxidStripeWebhookStateTest extends TestCase
{
    private InMemoryConfVars $vars;

    protected function setUp(): void
    {
        $this->vars = new InMemoryConfVars();
    }

    public function testEndpointId_IsPerMode(): void
    {
        $this->vars->values = ['sStripeWebhookEndpointIdTest' => 'we_test', 'sStripeWebhookEndpointIdLive' => 'we_live'];

        self::assertSame('we_test', $this->state()->endpointId('test'));
        self::assertSame('we_live', $this->state()->endpointId('live'));
    }

    public function testHasSecret_PerModeSecret(): void
    {
        $this->vars->values = ['sStripeWebhookEndpointSecretTest' => 'whsec_a'];

        self::assertTrue($this->state()->hasSecret('test'));
        self::assertFalse($this->state()->hasSecret('live'));
    }

    public function testRegisteredUrl_IsPerMode(): void
    {
        $this->vars->values = [
            'sStripeWebhookEndpointUrlTest' => 'https://shop.example/test&shp=1',
            'sStripeWebhookEndpointUrlLive' => 'https://shop.example/live&shp=1',
            'sStripeWebhookEndpoint' => 'https://shop.example/legacy',
        ];

        self::assertSame('https://shop.example/test&shp=1', $this->state()->registeredUrl('test'));
        self::assertSame('https://shop.example/live&shp=1', $this->state()->registeredUrl('live'));
    }

    public function testRegisteredUrl_WithoutAPerModeUrl_IsTheUrlTheSettingsFormShows(): void
    {
        $this->vars->values = ['sStripeWebhookEndpoint' => 'https://shop.example/legacy&shp=1'];

        self::assertSame('https://shop.example/legacy&shp=1', $this->state()->registeredUrl('test'));
    }

    private function state(): OxidStripeWebhookState
    {
        return new OxidStripeWebhookState($this->vars);
    }
}
