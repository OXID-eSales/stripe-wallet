<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use Doctrine\DBAL\Connection;

/**
 * One run per scope at a time, across every host that shares the database (MySQL named lock). The lock dies with the
 * connection, so a killed run never leaves it behind.
 */
class LegacyCustomerMigrationLock
{
    private const PREFIX = 'oe_stripe_legacy_customer:';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function acquire(string $scope): bool
    {
        $granted = $this->connection->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $this->name($scope)]);

        // 1 = granted, 0 = held by another session, NULL = error.
        return is_numeric($granted) && (int) $granted === 1;
    }

    public function release(string $scope): void
    {
        $this->connection->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $this->name($scope)]);
    }

    /** MySQL lock names are limited to 64 characters; a scope is up to 128. */
    private function name(string $scope): string
    {
        return self::PREFIX . substr(hash('sha256', $scope), 0, 40);
    }
}
