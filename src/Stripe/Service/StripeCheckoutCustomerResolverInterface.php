<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

/**
 * The Stripe customer a Checkout Session is created for, and whether it offers saved cards — one rule for every path
 * that creates a session (classic checkout, OPC, headless).
 *
 * @since STRP-189
 */
interface StripeCheckoutCustomerResolverInterface
{
    /**
     * @param object|null $user   the shop user of the SERVER-side session or checkout context (never request data)
     * @param string      $userId that user's id; '' when there is none
     *
     * @return array{customerId: ?string, savedCards: bool, email: ?string} `email`: the shop e-mail the session
     *         prefills - through the customer when there is one, else as `customer_email` (guests)
     */
    public function resolve(?object $user, string $userId): array;
}
