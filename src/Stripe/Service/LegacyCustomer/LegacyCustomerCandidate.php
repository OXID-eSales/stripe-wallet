<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

/**
 * One Stripe customer id a user has outside the scoped mapping (STRP-188 phase 2):
 *
 * - ORIGIN_PRE_SCOPING:   a payment-base row written before scoping (provider '' and scope '')
 * - ORIGIN_LEGACY_MODULE: `oxuser.STRIPECUSTOMERID`, written by the legacy oxid-esales/stripe-module
 */
final readonly class LegacyCustomerCandidate
{
    public const ORIGIN_PRE_SCOPING = 'pre-scoping';
    public const ORIGIN_LEGACY_MODULE = 'legacy-module';

    /** Processing order: a row of the new module wins over the legacy module's column. */
    public const ORIGINS = [self::ORIGIN_PRE_SCOPING, self::ORIGIN_LEGACY_MODULE];

    public function __construct(
        public string $origin,
        public string $userId,
        public string $customerId
    ) {
    }
}
