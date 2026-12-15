<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Adapter\Helper;

use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\Payments\Stripe\Adapter\Helper\StripeErrorClass;
use OxidEsales\Payments\Stripe\Adapter\Helper\StripeExceptionConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\UnknownApiErrorException;

/**
 * STRP-188 phase 2: a bulk run retries what is transient, skips what is missing and stops on what is fatal.
 */
#[CoversClass(StripeErrorClass::class)]
final class StripeErrorClassTest extends TestCase
{
    /**
     * @return iterable<string, array{ApiErrorException, string}>
     */
    public static function sdkErrors(): iterable
    {
        yield 'rate limit' => [RateLimitException::factory('slow down', 429), StripeErrorClass::TRANSIENT];
        yield 'connection' => [ApiConnectionException::factory('no route'), StripeErrorClass::TRANSIENT];
        yield 'stripe 503' => [UnknownApiErrorException::factory('down', 503), StripeErrorClass::TRANSIENT];
        yield 'lock timeout 409' => [
            InvalidRequestException::factory('locked', 409, null, self::body('lock_timeout')),
            StripeErrorClass::TRANSIENT,
        ];
        yield 'resource missing' => [
            InvalidRequestException::factory('No such customer', 404, null, self::body('resource_missing')),
            StripeErrorClass::MISSING,
        ];
        yield 'invalid key' => [AuthenticationException::factory('Invalid API Key', 401), StripeErrorClass::FATAL];
        yield 'no permission' => [PermissionException::factory('forbidden', 403), StripeErrorClass::FATAL];
        yield 'bad request' => [
            InvalidRequestException::factory('bad', 400, null, self::body('parameter_invalid_empty')),
            StripeErrorClass::PERMANENT,
        ];
    }

    /**
     * The JSON body Stripe sends with an API error; the SDK builds the error object (and its code) from it.
     *
     * @return array{error: array{code: string, message: string}}
     */
    private static function body(string $code): array
    {
        return ['error' => ['code' => $code, 'message' => $code]];
    }

    #[DataProvider('sdkErrors')]
    public function testOf_ClassifiesTheSdkErrorBehindTheAdapterException(ApiErrorException $sdkError, string $class): void
    {
        $this->assertSame($class, StripeErrorClass::of(StripeExceptionConverter::convert($sdkError)));
    }

    public function testOf_WithoutSdkError_FallsBackToTheErrorCode(): void
    {
        $this->assertSame(StripeErrorClass::TRANSIENT, StripeErrorClass::of(new PaymentAdapterException('stripe', 'rate_limit')));
        $this->assertSame(StripeErrorClass::MISSING, StripeErrorClass::of(new PaymentAdapterException('stripe', 'resource_missing')));
        $this->assertSame(StripeErrorClass::PERMANENT, StripeErrorClass::of(new PaymentAdapterException('stripe', 'card_declined')));
    }
}
