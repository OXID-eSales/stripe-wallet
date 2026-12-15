<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use RuntimeException;

/**
 * The run could not start: another run holds the scope, or the shop's Stripe account is not known.
 */
final class LegacyCustomerMigrationBlockedException extends RuntimeException
{
}
