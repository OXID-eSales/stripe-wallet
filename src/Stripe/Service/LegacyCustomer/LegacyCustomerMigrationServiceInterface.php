<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

/**
 * STRP-188 phase 2: moves Stripe customer ids kept outside the scoped mapping into it, for the shop's current scope.
 */
interface LegacyCustomerMigrationServiceInterface
{
    /** The scope (`<account>:<live|test>`) the active shop migrates into. */
    public function scope(): string;

    /**
     * Candidates still open per origin, for a progress total; null for an origin this shop does not have.
     *
     * @return array<string, int|null>
     */
    public function pending(LegacyCustomerMigrationOptions $options): array;

    /**
     * @param callable(LegacyCustomerOutcome): void $onOutcome  called once per candidate, in order
     * @param callable(): bool                      $shouldStop polled between candidates (graceful interrupt)
     *
     * @throws LegacyCustomerMigrationBlockedException when another run holds the scope or the account is unknown
     */
    public function migrate(
        LegacyCustomerMigrationOptions $options,
        callable $onOutcome,
        callable $shouldStop
    ): LegacyCustomerMigrationReport;
}
