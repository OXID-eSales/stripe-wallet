<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Core;

use OxidEsales\Payments\Stripe\Core\CheckoutEmailFingerprint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * STRP-188 (e-mail prefill): a reused Checkout Session must still prefill the shop e-mail of today.
 */
#[CoversClass(CheckoutEmailFingerprint::class)]
final class CheckoutEmailFingerprintTest extends TestCase
{
    public function testTheSameEmailMatchesWhateverItsCaseAndSpaces(): void
    {
        $metadata = [CheckoutEmailFingerprint::METADATA_KEY => CheckoutEmailFingerprint::of('Anna@Example.com')];

        self::assertTrue(CheckoutEmailFingerprint::matches($metadata, ' anna@example.com '));
    }

    public function testAnotherEmailDoesNotMatch(): void
    {
        $metadata = [CheckoutEmailFingerprint::METADATA_KEY => CheckoutEmailFingerprint::of('anna@example.com')];

        self::assertFalse(CheckoutEmailFingerprint::matches($metadata, 'bob@example.com'));
    }

    public function testASessionMadeWithoutAnEmailFitsAnyEmail(): void
    {
        self::assertTrue(CheckoutEmailFingerprint::matches([], 'anna@example.com'));
    }

    public function testASessionMadeForAnEmailDoesNotFitAUserWithout(): void
    {
        $metadata = [CheckoutEmailFingerprint::METADATA_KEY => CheckoutEmailFingerprint::of('anna@example.com')];

        self::assertFalse(CheckoutEmailFingerprint::matches($metadata, ''));
    }

    public function testTheFingerprintIsNotTheEmail(): void
    {
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', CheckoutEmailFingerprint::of('anna@example.com'));
    }
}
