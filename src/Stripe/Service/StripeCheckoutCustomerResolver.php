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
 * - "Saved cards" ON and a registered customer (an OXID guest account has no password): the session gets the
 *   customer and offers saving, reusing and removing cards.
 * - "Send customer email address to Stripe" ON: the session gets the customer for the e-mail prefill, for any user,
 *   as it always did - but never saved cards for a guest.
 * - Otherwise: no customer.
 *
 * The user is the one the caller read from its own server-side context; nothing in a request can name a user or a
 * customer. A failure to resolve the customer never stops the checkout: it continues without a customer and without
 * saved cards.
 *
 * @since STRP-189
 */
final class StripeCheckoutCustomerResolver implements StripeCheckoutCustomerResolverInterface
{
    private const NONE = ['customerId' => null, 'savedCards' => false];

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
        if ((!$savedCards && !$emailPrefill) || $user === null || $userId === '') {
            return self::NONE;
        }

        $email = $this->field($user, 'oxusername');
        if ($email === '') {
            return self::NONE;
        }
        $offerSavedCards = $savedCards && $this->field($user, 'oxpassword') !== '';
        if (!$offerSavedCards && !$emailPrefill) {
            return self::NONE;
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

            return self::NONE;
        }

        return ['customerId' => $customerId, 'savedCards' => $offerSavedCards];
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
