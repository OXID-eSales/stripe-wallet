<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

/**
 * Where a Stripe customer id of the active shop is valid: the scope stripe-wallet supplies to payment-base's customer
 * mapping (payment-base stores it without interpreting it).
 *
 * @since stripe-saved-cards v1.0.0
 */
interface StripeCustomerScopeInterface
{
    /**
     * @throws StripeCustomerScopeUnknownException when the shop's Stripe account is not known
     */
    public function current(): string;
}
