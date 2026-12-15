<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Adapter\Helper;

use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;

/**
 * What a failed Stripe call means for a caller that repeats calls in bulk (STRP-188 legacy customer migration):
 *
 * - TRANSIENT: try again later - rate limit, connection, Stripe 5xx, 409 lock/idempotency conflict
 * - MISSING:   Stripe definitively answers "no such object" (`resource_missing`) for this key
 * - FATAL:     every further call fails the same way - the key is invalid or lacks the permission; stop the run
 * - PERMANENT: this one call fails, the next ones may not
 *
 * Reads the SDK exception kept as `previous` by {@see StripeExceptionConverter}, so callers outside the adapter never
 * see a \Stripe type.
 */
final class StripeErrorClass
{
    public const TRANSIENT = 'transient';
    public const MISSING = 'missing';
    public const FATAL = 'fatal';
    public const PERMANENT = 'permanent';

    private const TRANSIENT_CODES = ['rate_limit', 'lock_timeout', 'idempotency_key_in_use'];

    public static function of(PaymentAdapterException $error): string
    {
        if ($error->getErrorCode() === 'resource_missing') {
            return self::MISSING;
        }

        $sdkError = $error->getPrevious();
        if ($sdkError instanceof AuthenticationException || $sdkError instanceof PermissionException) {
            return self::FATAL;
        }
        if ($sdkError instanceof RateLimitException || $sdkError instanceof ApiConnectionException) {
            return self::TRANSIENT;
        }
        if ($sdkError instanceof ApiErrorException && self::isTransientStatus($sdkError->getHttpStatus())) {
            return self::TRANSIENT;
        }

        return in_array($error->getErrorCode(), self::TRANSIENT_CODES, true) ? self::TRANSIENT : self::PERMANENT;
    }

    private static function isTransientStatus(?int $status): bool
    {
        return $status !== null && ($status === 409 || $status === 429 || $status >= 500);
    }
}
