<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;

/**
 * Reads the candidates of one origin in batches, keyset-paginated by user id: every batch is one indexed range read,
 * however large the user table, and no OFFSET walks over rows already done.
 *
 * "Ignore existing" is part of the query: a user who already has a row for (stripe, scope) is never a candidate, so a
 * re-run picks up only what is still open. Users are not filtered by shop: whether a customer id belongs to this
 * shop's Stripe account is answered by Stripe, not by OXSHOPID (mall users, subshops sharing one account).
 */
class LegacyCustomerSource
{
    private const LEGACY_COLUMN_SQL = "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oxuser' AND COLUMN_NAME = 'STRIPECUSTOMERID'";

    private const LEGACY_MODULE_FROM = "FROM oxuser u
            LEFT JOIN oe_payments_customer s
              ON s.OXUSERID = u.OXID AND s.OXPROVIDER = :provider AND s.OXSCOPE = :scope
            WHERE LEFT(u.STRIPECUSTOMERID, 4) = 'cus_' AND s.OXID IS NULL AND u.OXID > :after";

    private const PRE_SCOPING_FROM = "FROM oe_payments_customer c
            LEFT JOIN oe_payments_customer s
              ON s.OXUSERID = c.OXUSERID AND s.OXPROVIDER = :provider AND s.OXSCOPE = :scope
            WHERE c.OXPROVIDER = '' AND c.OXSCOPE = '' AND LEFT(c.OXPAYMENTCUSTOMERID, 4) = 'cus_'
              AND s.OXID IS NULL AND c.OXUSERID > :after";

    private const SELECT = [
        LegacyCustomerCandidate::ORIGIN_LEGACY_MODULE => 'SELECT u.OXID AS USERID, u.STRIPECUSTOMERID AS CUSTOMERID ',
        LegacyCustomerCandidate::ORIGIN_PRE_SCOPING =>
            'SELECT c.OXUSERID AS USERID, c.OXPAYMENTCUSTOMERID AS CUSTOMERID ',
    ];

    private const ORDER = [
        LegacyCustomerCandidate::ORIGIN_LEGACY_MODULE => ' ORDER BY u.OXID LIMIT ',
        LegacyCustomerCandidate::ORIGIN_PRE_SCOPING => ' ORDER BY c.OXUSERID LIMIT ',
    ];

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    /**
     * The legacy module adds `oxuser.STRIPECUSTOMERID`; a shop that never ran it has no such column.
     */
    public function isAvailable(string $origin): bool
    {
        if ($origin !== LegacyCustomerCandidate::ORIGIN_LEGACY_MODULE) {
            return true;
        }

        return self::integer($this->connection->fetchOne(self::LEGACY_COLUMN_SQL)) > 0;
    }

    public function count(string $origin, string $scope, string $after): int
    {
        return self::integer(
            $this->connection->fetchOne('SELECT COUNT(*) ' . $this->from($origin), $this->params($scope, $after))
        );
    }

    /**
     * @return list<LegacyCustomerCandidate> at most $size candidates with a user id greater than $after, ascending
     */
    public function batch(string $origin, string $scope, string $after, int $size): array
    {
        $sql = self::SELECT[$origin] . $this->from($origin) . self::ORDER[$origin] . max(1, $size);
        $rows = $this->connection->fetchAllAssociative($sql, $this->params($scope, $after));

        return array_values(array_map(
            static fn (array $row): LegacyCustomerCandidate => new LegacyCustomerCandidate(
                $origin,
                is_string($row['USERID'] ?? null) ? $row['USERID'] : '',
                is_string($row['CUSTOMERID'] ?? null) ? trim($row['CUSTOMERID']) : ''
            ),
            $rows
        ));
    }

    /**
     * Which of these customer ids a user already has in this scope - one query per batch. A customer id belongs to one
     * shop user: mapping it to a second one would show the first user's saved cards to the second.
     *
     * @param list<string> $customerIds
     *
     * @return array<string, string> customer id => user id
     */
    public function owners(string $scope, array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }
        $params = ['provider' => StripeDefinitions::PROVIDER, 'scope' => $scope];
        $placeholders = [];
        foreach (array_values(array_unique($customerIds)) as $i => $customerId) {
            $placeholders[] = ':c' . $i;
            $params['c' . $i] = $customerId;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT OXPAYMENTCUSTOMERID AS CUSTOMERID, OXUSERID AS USERID FROM oe_payments_customer'
            . ' WHERE OXPROVIDER = :provider AND OXSCOPE = :scope'
            . ' AND OXPAYMENTCUSTOMERID IN (' . implode(', ', $placeholders) . ')',
            $params
        );
        $owners = [];
        foreach ($rows as $row) {
            if (is_string($row['CUSTOMERID'] ?? null) && is_string($row['USERID'] ?? null)) {
                $owners[$row['CUSTOMERID']] = $row['USERID'];
            }
        }

        return $owners;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function from(string $origin): string
    {
        return match ($origin) {
            LegacyCustomerCandidate::ORIGIN_LEGACY_MODULE => self::LEGACY_MODULE_FROM,
            LegacyCustomerCandidate::ORIGIN_PRE_SCOPING => self::PRE_SCOPING_FROM,
            default => throw new InvalidArgumentException('Unknown legacy customer origin: ' . $origin),
        };
    }

    /**
     * @return array<string, string>
     */
    private function params(string $scope, string $after): array
    {
        return ['provider' => StripeDefinitions::PROVIDER, 'scope' => $scope, 'after' => $after];
    }
}
