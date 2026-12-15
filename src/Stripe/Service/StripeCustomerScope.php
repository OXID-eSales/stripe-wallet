<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

/**
 * stripe-saved-cards (STRP-188) UC-05: a Stripe customer exists on one account in one mode — a test customer is
 * unknown in live mode, an account's customer unknown to another account. `<account id>:<live|test>` therefore names
 * where the customer id of the active shop is valid: switching mode or running subshops on other accounts gives
 * another scope, never another scope's customer.
 *
 * @since stripe-saved-cards v1.0.0
 */
final class StripeCustomerScope implements StripeCustomerScopeInterface
{
    public function __construct(
        private readonly ShopStripeAccountInterface $account,
        private readonly ModuleConfigurationServiceInterface $config
    ) {
    }

    public function current(): string
    {
        $accountId = $this->account->id();
        if ($accountId === '') {
            throw new StripeCustomerScopeUnknownException(
                'The Stripe account of this shop is not known; no customer scope (register the webhook to store it)'
            );
        }

        return $accountId . ':' . ($this->config->isTestMode() ? 'test' : 'live');
    }
}
