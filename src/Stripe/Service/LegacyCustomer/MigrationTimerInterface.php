<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

/**
 * Monotonic time and waiting for the pacing and backoff of {@see StripeCallPolicy}.
 */
interface MigrationTimerInterface
{
    /** Seconds on a monotonic clock. */
    public function now(): float;

    public function sleep(float $seconds): void;
}
