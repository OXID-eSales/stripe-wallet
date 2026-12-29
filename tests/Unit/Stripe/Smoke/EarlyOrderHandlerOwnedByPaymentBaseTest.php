<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Smoke;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * OPC-312: payment-base defines its EarlyOrderCreationHandler service itself (from v1.8.0-rc9). A copy here would
 * override that definition and bind the constructor by name again, so the next constructor change in payment-base
 * would break this module.
 */
final class EarlyOrderHandlerOwnedByPaymentBaseTest extends TestCase
{
    private const SERVICES_FILE = __DIR__ . '/../../../../services.yaml';
    private const HANDLER = 'OxidEsales\PaymentBase\EventSystem\Handler\EarlyOrderCreationHandler';

    #[Test]
    public function theModuleDoesNotRedefinePaymentBasesEarlyOrderHandler(): void
    {
        $parsed = Yaml::parseFile(self::SERVICES_FILE, Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($parsed);
        self::assertIsArray($parsed['services']);

        self::assertArrayNotHasKey(self::HANDLER, $parsed['services']);
    }

    /**
     * The handler's debug lines keep going to log/stripe/stripe_events_*.log (log level "debug"): through
     * payment-base's one-method logger seam, not through a copy of the handler.
     */
    #[Test]
    public function theHandlersDebugLogIsStripesEventLogThroughPaymentBasesSeam(): void
    {
        $parsed = Yaml::parseFile(self::SERVICES_FILE, Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($parsed);
        self::assertIsArray($parsed['services']);
        $seam = $parsed['services']['oe.payment_base.early_order_event_logger'] ?? null;

        self::assertIsArray($seam);
        self::assertSame('stripe.events.file_logger', $seam['alias']);
    }
}
