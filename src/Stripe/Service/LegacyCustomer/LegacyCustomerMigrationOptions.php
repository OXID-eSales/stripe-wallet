<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use InvalidArgumentException;

final readonly class LegacyCustomerMigrationOptions
{
    /**
     * @param bool         $apply                  write the mapping; false = dry run (Stripe is asked, nothing written)
     * @param list<string> $origins                LegacyCustomerCandidate::ORIGIN_*, processed in ORIGINS order
     * @param int          $batchSize              candidates read per query
     * @param int          $limit                  stop after this many candidates; 0 = no limit
     * @param float        $ratePerSecond          Stripe calls per second; 0 = unpaced
     * @param int          $maxRetries             retries of one transient Stripe failure
     * @param int          $maxConsecutiveFailures abort after this many failed candidates in a row; 0 = never
     * @param string       $after                  start after this user id (resume); '' = from the start
     */
    public function __construct(
        public bool $apply,
        public array $origins,
        public int $batchSize,
        public int $limit,
        public float $ratePerSecond,
        public int $maxRetries,
        public int $maxConsecutiveFailures,
        public string $after
    ) {
        $unknown = array_diff($origins, LegacyCustomerCandidate::ORIGINS);
        if ($origins === [] || $unknown !== []) {
            throw new InvalidArgumentException('Unknown or no source: ' . implode(', ', $unknown));
        }
        if ($batchSize < 1 || $batchSize > 10000) {
            throw new InvalidArgumentException('The batch size must be between 1 and 10000');
        }
        if ($limit < 0 || $ratePerSecond < 0 || $maxRetries < 0 || $maxConsecutiveFailures < 0) {
            throw new InvalidArgumentException('limit, rate, retries and failure threshold must not be negative');
        }
    }

    /**
     * @return list<string> the selected origins in processing order
     */
    public function orderedOrigins(): array
    {
        return array_values(array_intersect(LegacyCustomerCandidate::ORIGINS, $this->origins));
    }
}
