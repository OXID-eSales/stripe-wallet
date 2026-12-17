<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * STRP-188 / STRP-189: the one customer rule of every Stripe Checkout Session.
 *
 * - A registered customer (an OXID guest account has no password) with "Saved cards" or "Send customer email address
 *   to Stripe" ON: the session gets the Stripe customer, whose e-mail Checkout prefills (kept equal to the shop
 *   e-mail by StripeCustomerService); with "Saved cards" it also offers saving, reusing and removing cards.
 * - A guest with "Send customer email address to Stripe" ON: the e-mail only (`customer_email`), no Stripe customer -
 *   nothing a card could be saved on (STRP-190).
 * - Otherwise: neither.
 *
 * `email` is the shop e-mail (`oxusername`) the session is made for, null when the session carries none.
 *
 * The user is the one the caller read from its own server-side context; nothing in a request can name a user or a
 * customer. A failure to resolve the customer never stops the checkout: it continues without a customer and without
 * saved cards, with the e-mail prefill when that setting is on.
 *
 * @since STRP-189
 */
final class StripeCheckoutCustomerResolver implements StripeCheckoutCustomerResolverInterface
{
    private const NONE = ['customerId' => null, 'savedCards' => false, 'email' => null];

    public function __construct(
        private readonly ModuleConfigurationServiceInterface $config,
        private readonly StripeCustomerServiceInterface $customers,
        private readonly ThrowableSummaryInterface $throwableSummary,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resolve(?object $user, string $userId): array
    {
        $savedCards = $this->config->areSavedCardsEnabled();
        $emailPrefill = $this->config->shouldProvideCustomerEmail();
        if ($user === null || (!$savedCards && !$emailPrefill) || $userId === '') {
            return self::NONE;
        }
        $email = $this->field($user, 'oxusername');
        if ($email === '') {
            return self::NONE;
        }

        $prefillOnly = ['customerId' => null, 'savedCards' => false, 'email' => $emailPrefill ? $email : null];
        if ($this->field($user, 'oxpassword') === '') {
            return $prefillOnly;
        }

        try {
            $customerId = $this->customers->resolveStripeCustomerId(
                $userId,
                $email,
                trim($this->field($user, 'oxfname') . ' ' . $this->field($user, 'oxlname'))
            );
        } catch (Throwable $e) {
            $this->logger->warning('Stripe customer not resolved; the checkout continues without one', [
                'userId' => $userId,
                'throwable' => $this->throwableSummary->fromThrowable($e),
            ]);

            return $prefillOnly;
        }

        return ['customerId' => $customerId, 'savedCards' => $savedCards, 'email' => $email];
    }

    private function field(object $user, string $name): string
    {
        if (!method_exists($user, 'getFieldData')) {
            return '';
        }
        /** @phpstan-ignore-next-line OXID core: getFieldData() on a dynamic user object */
        $value = $user->getFieldData($name);

        return is_string($value) ? $value : '';
    }
}
