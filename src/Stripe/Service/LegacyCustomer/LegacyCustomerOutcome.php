<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

/**
 * What happened to one candidate. In a dry run MIGRATED means "--apply would migrate it".
 */
final readonly class LegacyCustomerOutcome
{
    public const MIGRATED = 'migrated';
    /** The user already has a customer for this scope (written by a checkout, or earlier in this run). */
    public const ALREADY_MAPPED = 'already_mapped';
    /** Another shop user already has this customer id in this scope; it is never shared. */
    public const CLAIMED_BY_OTHER_USER = 'claimed_by_other_user';
    /** Stripe does not know the id with this shop's key: it belongs to the other mode or another account. */
    public const NOT_IN_SCOPE = 'not_in_scope';
    /** The customer was deleted at Stripe. */
    public const DELETED = 'deleted';
    /** The stored value is not a Stripe customer id. */
    public const INVALID_ID = 'invalid_id';
    /** Stripe could not answer (after the retries) or the write failed; a re-run tries again. */
    public const FAILED = 'failed';

    public const STATUSES = [
        self::MIGRATED,
        self::ALREADY_MAPPED,
        self::CLAIMED_BY_OTHER_USER,
        self::NOT_IN_SCOPE,
        self::DELETED,
        self::INVALID_ID,
        self::FAILED,
    ];

    public function __construct(
        public LegacyCustomerCandidate $candidate,
        public string $status,
        public string $detail,
        public int $stripeCalls
    ) {
    }

    /**
     * @return array<string, int|string> one line of the JSON report - ids only, no e-mail or name
     */
    public function toArray(): array
    {
        return [
            'origin' => $this->candidate->origin,
            'userId' => $this->candidate->userId,
            'customerId' => $this->candidate->customerId,
            'status' => $this->status,
            'detail' => $this->detail,
            'stripeCalls' => $this->stripeCalls,
        ];
    }
}
