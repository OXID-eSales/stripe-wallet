<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use OxidEsales\Payments\Stripe\Service\Factory\StripeAdapterFactoryInterface;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScopeInterface;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScopeUnknownException;
use Psr\Log\LoggerInterface;

/**
 * STRP-188 phase 2. The checkout adopts a pre-scoping customer lazily, one user at a time; this service does the same
 * for every user at once, on the operator's command, and also takes the customer ids of the legacy
 * oxid-esales/stripe-module (`oxuser.STRIPECUSTOMERID`), which the checkout never reads.
 *
 * A legacy id names no mode and no account, so the scope it is valid in is found out by asking Stripe with the active
 * shop's key: known (and not deleted) -> mapped to this scope; `resource_missing` -> left for the other mode or
 * account (run the command again there). Nothing is ever overwritten; the source columns and rows stay as they are.
 */
final class LegacyCustomerMigrationService implements LegacyCustomerMigrationServiceInterface
{
    public function __construct(
        private readonly StripeCustomerScopeInterface $customerScope,
        private readonly LegacyCustomerSource $source,
        private readonly LegacyCustomerAdopter $adopter,
        private readonly LegacyCustomerMigrationLock $lock,
        private readonly StripeAdapterFactoryInterface $adapterFactory,
        private readonly MigrationTimerInterface $timer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function scope(): string
    {
        try {
            return $this->customerScope->current();
        } catch (StripeCustomerScopeUnknownException $error) {
            throw new LegacyCustomerMigrationBlockedException($error->getMessage(), 0, $error);
        }
    }

    public function pending(LegacyCustomerMigrationOptions $options): array
    {
        $scope = $this->scope();
        $pending = [];
        foreach ($options->orderedOrigins() as $origin) {
            $pending[$origin] = $this->source->isAvailable($origin)
                ? $this->source->count($origin, $scope, $options->after)
                : null;
        }

        return $pending;
    }

    public function migrate(
        LegacyCustomerMigrationOptions $options,
        callable $onOutcome,
        callable $shouldStop
    ): LegacyCustomerMigrationReport {
        $scope = $this->scope();
        if (!$this->lock->acquire($scope)) {
            throw new LegacyCustomerMigrationBlockedException(
                'Another legacy customer migration is running for scope ' . $scope
            );
        }
        try {
            $report = new LegacyCustomerMigrationReport($scope, $options->apply);
            $this->logger->info(
                'Legacy Stripe customer migration started',
                ['scope' => $scope, 'apply' => $options->apply]
            );
            $this->newRun($options, $report, $onOutcome, $shouldStop)->execute();
            $this->logger->info('Legacy Stripe customer migration finished', $this->summary($report));

            return $report;
        } finally {
            $this->lock->release($scope);
        }
    }

    /**
     * @param callable(LegacyCustomerOutcome): void $onOutcome
     * @param callable(): bool                      $shouldStop
     */
    private function newRun(
        LegacyCustomerMigrationOptions $options,
        LegacyCustomerMigrationReport $report,
        callable $onOutcome,
        callable $shouldStop
    ): LegacyCustomerMigrationRun {
        return new LegacyCustomerMigrationRun(
            $options,
            $report,
            $this->source,
            $this->adopter,
            $this->adapterFactory->getStripeAdapter(),
            new StripeCallPolicy($this->timer, $options->ratePerSecond, $options->maxRetries),
            $this->logger,
            $onOutcome,
            $shouldStop
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(LegacyCustomerMigrationReport $report): array
    {
        $summary = ['scope' => $report->scope, 'apply' => $report->apply, 'stop' => $report->stopKind()];
        foreach (LegacyCustomerOutcome::STATUSES as $status) {
            $summary[$status] = $report->countOf($status);
        }

        return $summary;
    }
}
