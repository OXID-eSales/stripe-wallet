<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service\LegacyCustomer;

use OxidEsales\Payments\Stripe\Service\LegacyCustomer\MigrationTimerInterface;

/**
 * Virtual time: sleeping advances the clock instantly and is recorded.
 */
final class FakeMigrationTimer implements MigrationTimerInterface
{
    public float $now = 1000.0;

    /** @var list<float> */
    public array $sleeps = [];

    public function now(): float
    {
        return $this->now;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->now += $seconds;
    }
}
