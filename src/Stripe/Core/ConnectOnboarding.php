<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Core;

/**
 * "Connect with Stripe" (STRP-187): where the onboarding goes and how it comes back.
 *
 * The admin starts it (StripeConnect::stripeStartOnBoarding), the Connect middleware runs the Stripe OAuth and POSTs
 * the credentials to the way back - the shop's own frontend URL (its own domain, or the main shop's URL plus &shp),
 * StripeConnectReturnController. The way back carries a one-time ticket and nothing of the admin session: whoever
 * sees the URL (middleware logs, browser history) holds at most one unused, short-lived permission to set this shop's
 * keys for this mode.
 */
final class ConnectOnboarding
{
    public const RETURN_CONTROLLER = 'StripeConnectReturn';

    /**
     * The middleware hosts are dev-osm (test) and osm (live); stripe-middleware-test.oxid-esales.com answers 404.
     */
    private const MIDDLEWARE_TEST_URL = 'https://dev-osm.oxid-esales.com/stripe-connect';
    private const MIDDLEWARE_LIVE_URL = 'https://osm.oxid-esales.com/stripe-connect';

    private const TICKET_PATTERN = '/^[a-f0-9]{64}$/';

    public static function middlewareUrl(string $mode, string $wayBack): string
    {
        $middleware = $mode === StripeDefinitions::MODE_LIVE ? self::MIDDLEWARE_LIVE_URL : self::MIDDLEWARE_TEST_URL;

        return $middleware . '?shop_redirect_url=' . rawurlencode($wayBack);
    }

    public static function wayBack(string $shopBaseUrl, string $ticket, string $mode, int $shopId): string
    {
        return $shopBaseUrl . 'index.php?cl=' . self::RETURN_CONTROLLER . '&ticket=' . $ticket
            . '&shop_param=' . $mode . ShopParameter::always($shopId);
    }

    public static function isMode(string $mode): bool
    {
        return $mode === StripeDefinitions::MODE_TEST || $mode === StripeDefinitions::MODE_LIVE;
    }

    public static function isTicket(string $ticket): bool
    {
        return preg_match(self::TICKET_PATTERN, $ticket) === 1;
    }

    /**
     * A secret (`sk_`) or restricted (`rk_`) key and a publishable key of the mode - never a webhook secret or the
     * other mode's key (VR-24 H4).
     */
    public static function areCredentialsOfMode(string $mode, string $secretKey, string $publishableKey): bool
    {
        if (!self::isMode($mode)) {
            return false;
        }

        $isSecret = str_starts_with($secretKey, 'sk_' . $mode . '_')
            || str_starts_with($secretKey, 'rk_' . $mode . '_');

        return $isSecret && str_starts_with($publishableKey, 'pk_' . $mode . '_');
    }
}
