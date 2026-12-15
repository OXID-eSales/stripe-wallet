<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

/**
 * Totals of one run. Per-candidate detail goes to the outcome callback (the command's JSON report); the report keeps
 * counters, the resume cursor per origin and the first failures only, so its memory does not grow with the data.
 */
final class LegacyCustomerMigrationReport
{
    public const STOP_LIMIT = 'limit';
    public const STOP_INTERRUPTED = 'interrupted';
    public const STOP_ABORTED = 'aborted';

    private const LISTED_FAILURES = 100;

    /** @var array<string, int> status => candidates */
    private array $counts;

    /** @var array<string, string> origin => last user id processed */
    private array $cursors = [];

    /** @var array<string, string> origin => why it was not read */
    private array $unavailable = [];

    /** @var list<LegacyCustomerOutcome> */
    private array $failures = [];

    private ?string $stopKind = null;
    private string $stopReason = '';
    private int $stripeCalls = 0;

    public function __construct(
        public readonly string $scope,
        public readonly bool $apply
    ) {
        $this->counts = array_fill_keys(LegacyCustomerOutcome::STATUSES, 0);
    }

    public function record(LegacyCustomerOutcome $outcome): void
    {
        $this->counts[$outcome->status]++;
        $this->cursors[$outcome->candidate->origin] = $outcome->candidate->userId;
        $this->stripeCalls += $outcome->stripeCalls;
        if ($outcome->status === LegacyCustomerOutcome::FAILED && count($this->failures) < self::LISTED_FAILURES) {
            $this->failures[] = $outcome;
        }
    }

    public function markUnavailable(string $origin, string $reason): void
    {
        $this->unavailable[$origin] = $reason;
    }

    public function stop(string $kind, string $reason): void
    {
        $this->stopKind = $kind;
        $this->stopReason = $reason;
    }

    public function isStopped(): bool
    {
        return $this->stopKind !== null;
    }

    public function stopKind(): ?string
    {
        return $this->stopKind;
    }

    public function stopReason(): string
    {
        return $this->stopReason;
    }

    public function countOf(string $status): int
    {
        return $this->counts[$status] ?? 0;
    }

    public function processed(): int
    {
        return array_sum($this->counts);
    }

    public function stripeCalls(): int
    {
        return $this->stripeCalls;
    }

    /**
     * @return array<string, string>
     */
    public function cursors(): array
    {
        return $this->cursors;
    }

    /**
     * @return array<string, string>
     */
    public function unavailable(): array
    {
        return $this->unavailable;
    }

    /**
     * @return list<LegacyCustomerOutcome> the first failures (all of them are in the JSON report)
     */
    public function listedFailures(): array
    {
        return $this->failures;
    }
}
