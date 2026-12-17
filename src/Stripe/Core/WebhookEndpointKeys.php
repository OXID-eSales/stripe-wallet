<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Core;

/**
 * The names under which the shop remembers its Stripe webhook endpoint, per mode.
 *
 * One place for them: the module configuration service (reads the secret), the admin form controller (writes id and
 * secret) and the admin API's webhook state (reads both) each carried their own copy of these strings.
 * Per-mode values live in the module's oxconfig variables, never in the settings form; LEGACY_URL is the mode-agnostic
 * endpoint URL the settings form still shows (the old mode-agnostic secret was moved once by
 * LegacyWebhookSecretMigration and is not read any more).
 */
final class WebhookEndpointKeys
{
    public const LEGACY_URL = 'sStripeWebhookEndpoint';

    private function __construct()
    {
    }

    public static function endpointId(string $mode): string
    {
        return $mode === StripeDefinitions::MODE_LIVE ? 'sStripeWebhookEndpointIdLive' : 'sStripeWebhookEndpointIdTest';
    }

    /**
     * STRP-187: the URL the endpoint was registered for. A subshop that inherited another shop's settings holds that
     * shop's endpoint id and secret; this URL tells it so (see WebhookUrlOwnership::isThisShopsEndpoint()).
     */
    public static function endpointUrl(string $mode): string
    {
        return $mode === StripeDefinitions::MODE_LIVE ? 'sStripeWebhookEndpointUrlLive' : 'sStripeWebhookEndpointUrlTest';
    }

    public static function secret(string $mode): string
    {
        return $mode === StripeDefinitions::MODE_LIVE
            ? 'sStripeWebhookEndpointSecretLive'
            : 'sStripeWebhookEndpointSecretTest';
    }

    public static function otherMode(string $mode): string
    {
        return $mode === StripeDefinitions::MODE_LIVE ? StripeDefinitions::MODE_TEST : StripeDefinitions::MODE_LIVE;
    }
}
