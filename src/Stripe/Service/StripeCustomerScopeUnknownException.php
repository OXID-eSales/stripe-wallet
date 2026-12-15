<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

use RuntimeException;

/**
 * The shop's Stripe account is not known, so a Stripe customer id cannot be scoped: no customer is resolved, the
 * checkout continues without one.
 *
 * @since stripe-saved-cards v1.0.0
 */
final class StripeCustomerScopeUnknownException extends RuntimeException
{
}
