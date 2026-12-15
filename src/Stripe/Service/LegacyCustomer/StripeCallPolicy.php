<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\Payments\Stripe\Adapter\Helper\StripeErrorClass;

/**
 * How one migration run calls Stripe:
 *
 * - pacing: at most $ratePerSecond calls per second, so a bulk run never eats the rate limit the live checkout of the
 *   same account needs (Stripe: 100 read requests/s live, 25 in test mode)
 * - retry: a TRANSIENT failure is tried again up to $maxRetries times, exponential backoff with jitter (1 s, 2 s, 4 s
 *   … capped at 30 s, each randomised to 50-100 %) so parallel runs of several subshops do not retry in lockstep
 *
 * Any other failure, and the last transient one, is rethrown unchanged. Only for idempotent calls (reads).
 */
final class StripeCallPolicy
{
    private const BASE_DELAY_SECONDS = 1.0;
    private const MAX_DELAY_SECONDS = 30.0;

    private float $nextSlot = 0.0;
    private int $lastAttempts = 0;

    public function __construct(
        private readonly MigrationTimerInterface $timer,
        private readonly float $ratePerSecond,
        private readonly int $maxRetries
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     *
     * @throws PaymentAdapterException
     */
    public function run(callable $call): mixed
    {
        $this->lastAttempts = 0;
        while (true) {
            $this->pace();
            $this->lastAttempts++;
            try {
                return $call();
            } catch (PaymentAdapterException $error) {
                if (!$this->mayRetry($error)) {
                    throw $error;
                }
                $this->timer->sleep($this->backoff($this->lastAttempts));
            }
        }
    }

    /** Attempts the last run() made, the successful or final one included. */
    public function lastAttempts(): int
    {
        return $this->lastAttempts;
    }

    private function mayRetry(PaymentAdapterException $error): bool
    {
        return $this->lastAttempts <= $this->maxRetries && StripeErrorClass::of($error) === StripeErrorClass::TRANSIENT;
    }

    private function pace(): void
    {
        if ($this->ratePerSecond <= 0.0) {
            return;
        }
        $now = $this->timer->now();
        if ($now < $this->nextSlot) {
            $this->timer->sleep($this->nextSlot - $now);
        }
        $this->nextSlot = max($now, $this->nextSlot) + 1.0 / $this->ratePerSecond;
    }

    private function backoff(int $attempt): float
    {
        $delay = min(self::MAX_DELAY_SECONDS, self::BASE_DELAY_SECONDS * 2 ** ($attempt - 1));

        return $delay / 2 + $delay / 2 * (mt_rand() / mt_getrandmax());
    }
}
