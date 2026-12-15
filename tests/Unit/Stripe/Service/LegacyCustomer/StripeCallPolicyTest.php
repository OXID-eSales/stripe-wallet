<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service\LegacyCustomer;

use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\StripeCallPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * STRP-188 phase 2: pacing protects the live checkout's rate limit, backoff rides out transient Stripe errors.
 */
#[CoversClass(StripeCallPolicy::class)]
final class StripeCallPolicyTest extends TestCase
{
    private FakeMigrationTimer $timer;

    protected function setUp(): void
    {
        $this->timer = new FakeMigrationTimer();
    }

    public function testRun_PacesCallsToTheConfiguredRate(): void
    {
        $policy = new StripeCallPolicy($this->timer, 4.0, 0);

        for ($i = 0; $i < 3; $i++) {
            $policy->run(static fn (): string => 'ok');
        }

        $this->assertSame([0.25, 0.25], $this->timer->sleeps, 'first call immediate, then one slot of 1/4 s each');
    }

    public function testRun_RateZero_IsUnpaced(): void
    {
        $policy = new StripeCallPolicy($this->timer, 0.0, 0);

        $policy->run(static fn (): string => 'ok');
        $policy->run(static fn (): string => 'ok');

        $this->assertSame([], $this->timer->sleeps);
    }

    public function testRun_TransientError_IsRetriedWithGrowingBackoffUntilItSucceeds(): void
    {
        $policy = new StripeCallPolicy($this->timer, 0.0, 5);
        $failures = 3;

        $result = $policy->run(static function () use (&$failures): string {
            if ($failures-- > 0) {
                throw new PaymentAdapterException('stripe', 'rate_limit');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(4, $policy->lastAttempts());
        $this->assertCount(3, $this->timer->sleeps);
        foreach ([1.0, 2.0, 4.0] as $i => $ceiling) {
            $this->assertGreaterThanOrEqual($ceiling / 2, $this->timer->sleeps[$i], 'jitter keeps at least half');
            $this->assertLessThanOrEqual($ceiling, $this->timer->sleeps[$i]);
        }
    }

    public function testRun_TransientErrorBeyondTheRetries_IsRethrown(): void
    {
        $policy = new StripeCallPolicy($this->timer, 0.0, 2);

        try {
            $policy->run(static fn () => throw new PaymentAdapterException('stripe', 'lock_timeout'));
            $this->fail('expected the last transient error');
        } catch (PaymentAdapterException $error) {
            $this->assertSame('lock_timeout', $error->getErrorCode());
        }
        $this->assertSame(3, $policy->lastAttempts(), 'one call plus two retries');
    }

    public function testRun_NonTransientError_IsRethrownWithoutRetry(): void
    {
        $policy = new StripeCallPolicy($this->timer, 0.0, 5);

        try {
            $policy->run(static fn () => throw new PaymentAdapterException('stripe', 'resource_missing'));
            $this->fail('expected resource_missing');
        } catch (PaymentAdapterException) {
        }
        $this->assertSame(1, $policy->lastAttempts());
        $this->assertSame([], $this->timer->sleeps);
    }
}
