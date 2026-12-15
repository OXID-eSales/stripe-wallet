<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\Payments\Stripe\Adapter\Helper\StripeErrorClass;
use OxidEsales\Payments\Stripe\Adapter\StripeCustomerAdapterInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One pass over the candidates of a scope: batch by batch, one Stripe retrieve per candidate, one write per confirmed
 * customer. Stops between candidates - never inside one - on the limit, on an interrupt, after too many failures in a
 * row (circuit breaker: Stripe or the database is down) and at once when Stripe rejects the key.
 */
final class LegacyCustomerMigrationRun
{
    private const CUSTOMER_ID_PATTERN = '/^cus_[A-Za-z0-9]{1,250}$/';

    private int $consecutiveFailures = 0;

    /** @var array<string, string> customer id => user id owning it in the scope, for the current batch */
    private array $owners = [];

    /** @var array<string, true> dry run: users the pre-scoping pass already counted (the DB does not exclude them) */
    private array $plannedUsers = [];

    /**
     * @param callable(LegacyCustomerOutcome): void $onOutcome
     * @param callable(): bool                      $shouldStop
     */
    public function __construct(
        private readonly LegacyCustomerMigrationOptions $options,
        private readonly LegacyCustomerMigrationReport $report,
        private readonly LegacyCustomerSource $source,
        private readonly LegacyCustomerAdopter $adopter,
        private readonly StripeCustomerAdapterInterface $stripe,
        private readonly StripeCallPolicy $policy,
        private readonly LoggerInterface $logger,
        private $onOutcome,
        private $shouldStop
    ) {
    }

    public function execute(): void
    {
        foreach ($this->options->orderedOrigins() as $origin) {
            if (!$this->source->isAvailable($origin)) {
                $this->report->markUnavailable($origin, 'oxuser.STRIPECUSTOMERID does not exist');
                continue;
            }
            $this->drain($origin);
            if ($this->report->isStopped()) {
                return;
            }
        }
    }

    private function drain(string $origin): void
    {
        $after = $this->options->after;
        do {
            $batch = $this->source->batch($origin, $this->report->scope, $after, $this->options->batchSize);
            $fullBatch = count($batch) === $this->options->batchSize;
            $this->owners = $this->source->owners(
                $this->report->scope,
                array_map(static fn (LegacyCustomerCandidate $c): string => $c->customerId, $batch)
            );
            foreach ($batch as $candidate) {
                if ($this->mustStop()) {
                    return;
                }
                $this->record($this->process($candidate));
                $after = $candidate->userId;
            }
        } while ($fullBatch);
    }

    private function mustStop(): bool
    {
        if ($this->report->isStopped()) {
            return true;
        }
        if ($this->options->limit > 0 && $this->report->processed() >= $this->options->limit) {
            $this->report->stop(LegacyCustomerMigrationReport::STOP_LIMIT, 'limit of ' . $this->options->limit);
        }
        if (!$this->report->isStopped() && ($this->shouldStop)()) {
            $this->report->stop(LegacyCustomerMigrationReport::STOP_INTERRUPTED, 'interrupted by signal');
        }

        return $this->report->isStopped();
    }

    private function process(LegacyCustomerCandidate $candidate): LegacyCustomerOutcome
    {
        if (preg_match(self::CUSTOMER_ID_PATTERN, $candidate->customerId) !== 1) {
            return $this->outcome($candidate, LegacyCustomerOutcome::INVALID_ID, 'not a Stripe customer id', 0);
        }
        $owner = $this->owners[$candidate->customerId] ?? $candidate->userId;
        if ($owner !== $candidate->userId) {
            return $this->outcome($candidate, LegacyCustomerOutcome::CLAIMED_BY_OTHER_USER, 'user ' . $owner, 0);
        }
        if (isset($this->plannedUsers[$candidate->userId])) {
            return $this->outcome($candidate, LegacyCustomerOutcome::ALREADY_MAPPED, 'pre-scoping row this run', 0);
        }
        try {
            $customer = $this->policy->run(fn () => $this->stripe->retrieveStripeCustomer($candidate->customerId));
        } catch (PaymentAdapterException $error) {
            return $this->stripeFailure($candidate, $error);
        }
        if ($customer->deleted) {
            return $this->outcome($candidate, LegacyCustomerOutcome::DELETED, 'deleted at Stripe', $this->calls());
        }

        return $this->adopt($candidate);
    }

    private function adopt(LegacyCustomerCandidate $candidate): LegacyCustomerOutcome
    {
        if (!$this->options->apply) {
            if ($candidate->origin === LegacyCustomerCandidate::ORIGIN_PRE_SCOPING) {
                $this->plannedUsers[$candidate->userId] = true;
            }

            return $this->outcome($candidate, LegacyCustomerOutcome::MIGRATED, 'dry run', $this->calls());
        }
        try {
            $status = $this->adopter->adopt($candidate, $this->report->scope);
        } catch (Throwable $error) {
            $detail = 'write: ' . $error->getMessage();

            return $this->outcome($candidate, LegacyCustomerOutcome::FAILED, $detail, $this->calls());
        }

        return $this->outcome($candidate, $status, '', $this->calls());
    }

    private function stripeFailure(
        LegacyCustomerCandidate $candidate,
        PaymentAdapterException $error
    ): LegacyCustomerOutcome {
        $class = StripeErrorClass::of($error);
        if ($class === StripeErrorClass::MISSING) {
            return $this->outcome($candidate, LegacyCustomerOutcome::NOT_IN_SCOPE, 'resource_missing', $this->calls());
        }
        if ($class === StripeErrorClass::FATAL) {
            $this->report->stop(
                LegacyCustomerMigrationReport::STOP_ABORTED,
                'Stripe rejected the API key (' . $error->getErrorCode() . '): ' . $error->getMessage()
            );
        }

        return $this->outcome(
            $candidate,
            LegacyCustomerOutcome::FAILED,
            'stripe ' . $class . ' ' . $error->getErrorCode() . ': ' . $error->getMessage(),
            $this->calls()
        );
    }

    private function record(LegacyCustomerOutcome $outcome): void
    {
        if ($outcome->status === LegacyCustomerOutcome::MIGRATED) {
            // A later candidate of the same batch with the same id is another user's: claimed now.
            $this->owners[$outcome->candidate->customerId] = $outcome->candidate->userId;
        }
        $this->report->record($outcome);
        ($this->onOutcome)($outcome);
        if ($outcome->status !== LegacyCustomerOutcome::FAILED) {
            $this->consecutiveFailures = 0;

            return;
        }
        $this->logger->warning('Legacy Stripe customer not migrated', $outcome->toArray());
        $this->consecutiveFailures++;
        $threshold = $this->options->maxConsecutiveFailures;
        if (!$this->report->isStopped() && $threshold > 0 && $this->consecutiveFailures >= $threshold) {
            $this->report->stop(
                LegacyCustomerMigrationReport::STOP_ABORTED,
                $threshold . ' failures in a row, last: ' . $outcome->detail
            );
        }
    }

    private function outcome(
        LegacyCustomerCandidate $candidate,
        string $status,
        string $detail,
        int $calls
    ): LegacyCustomerOutcome {
        return new LegacyCustomerOutcome($candidate, $status, $detail, $calls);
    }

    private function calls(): int
    {
        return $this->policy->lastAttempts();
    }
}
