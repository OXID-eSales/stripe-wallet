<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Core;

/**
 * STRP-188 (e-mail prefill): which shop e-mail a Checkout Session was made for, kept in the session's metadata as a
 * hash (Stripe shows metadata in the Dashboard; the address itself is in the session anyway). A session in flight is
 * reused only while the shopper's e-mail is still the one it prefills - otherwise the widget would show the old one.
 *
 * Stateless and deterministic, hence static - see the module's static-utility convention.
 */
final class CheckoutEmailFingerprint
{
    public const METADATA_KEY = 'email_fingerprint';

    public static function of(string $email): string
    {
        return substr(hash('sha256', strtolower(trim($email))), 0, 32);
    }

    /**
     * A session made without an e-mail (setting off, or created before this check) prefills none: it fits any user.
     *
     * @param array<string, mixed> $sessionMetadata
     */
    public static function matches(array $sessionMetadata, string $currentEmail): bool
    {
        $stored = $sessionMetadata[self::METADATA_KEY] ?? null;
        if (!is_string($stored) || $stored === '') {
            return true;
        }

        return trim($currentEmail) !== '' && hash_equals($stored, self::of($currentEmail));
    }
}
