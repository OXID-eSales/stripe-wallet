<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

/**
 * The one-time ticket of a "Connect with Stripe" onboarding (STRP-187), per shop and mode: issued when an admin
 * with the payment CONFIG right starts it, redeemed once by the way back.
 */
interface ConnectTicketInterface
{
    /**
     * A new ticket for the current shop and the mode; replaces the one issued before.
     */
    public function issue(string $mode): string;

    /**
     * True only for the current ticket of the current shop and the mode, unexpired; a matching ticket is used up
     * either way.
     */
    public function redeem(string $mode, string $ticket): bool;
}
