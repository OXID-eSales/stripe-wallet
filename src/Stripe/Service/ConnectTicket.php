<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

use OxidEsales\Payments\Stripe\Core\StripeDefinitions;
use OxidEsales\Payments\Stripe\GraphQL\Admin\Service\ModuleConfVarsInterface;

/**
 * Kept in the module-namespaced oxconfig variables `sStripeConnectTicketTest` / `sStripeConnectTicketLive` of the
 * shop as `<sha256 of the ticket>:<expiry unix time>` - the ticket itself is stored nowhere.
 *
 * An hour covers a Stripe onboarding that creates a new account; a newer start replaces an older ticket.
 */
final class ConnectTicket implements ConnectTicketInterface
{
    private const LIFETIME_SECONDS = 3600;

    public function __construct(private readonly ModuleConfVarsInterface $confVars)
    {
    }

    public function issue(string $mode): string
    {
        $ticket = bin2hex(random_bytes(32));
        $this->confVars->write($this->variable($mode), $this->hash($ticket) . ':' . (time() + self::LIFETIME_SECONDS));

        return $ticket;
    }

    public function redeem(string $mode, string $ticket): bool
    {
        [$hash, $expiry] = array_pad(explode(':', $this->confVars->read($this->variable($mode)), 2), 2, '');
        if ($hash === '' || $ticket === '' || !hash_equals($hash, $this->hash($ticket))) {
            return false;
        }

        $this->confVars->write($this->variable($mode), '');

        return ctype_digit($expiry) && (int) $expiry >= time();
    }

    private function hash(string $ticket): string
    {
        return hash('sha256', $ticket);
    }

    private function variable(string $mode): string
    {
        return $mode === StripeDefinitions::MODE_LIVE ? 'sStripeConnectTicketLive' : 'sStripeConnectTicketTest';
    }
}
