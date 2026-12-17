<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use DateTimeImmutable;
use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\PaymentBase\Contract\PaymentCustomer;
use OxidEsales\PaymentBase\Repository\PaymentCustomerAlreadyExistsException;
use OxidEsales\PaymentBase\Repository\PaymentCustomerRepositoryInterface;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;
use OxidEsales\Payments\Stripe\Service\Factory\StripeAdapterFactoryInterface;
use OxidEsales\Payments\Stripe\Adapter\Dto\StripeCustomerDto;
use Psr\Log\LoggerInterface;

/**
 * Resolves or creates Stripe Customer objects for OXID users.
 *
 * stripe-saved-cards (STRP-188) UC-05: the mapping user -> cus_ is kept per Stripe scope (account + mode, supplied by
 * StripeCustomerScope; payment-base stores it per user, provider and scope). Switching test <-> live or running
 * subshops on other accounts resolves another scope's row, never overwrites one - the saved cards of every scope stay
 * reachable. A row written before scoping is adopted lazily, once Stripe confirms its customer in the current scope.
 *
 * STRP-188 (e-mail prefill): Stripe Checkout prefills the e-mail of the customer object. A reused customer whose e-mail
 * differs from the one the user has in the shop now gets the shop's e-mail first; a failed update only logs.
 *
 * @since 2.0.0
 */
class StripeCustomerService implements StripeCustomerServiceInterface
{
    /** Stripe's error code for "this object does not exist". */
    private const STRIPE_ERROR_RESOURCE_MISSING = 'resource_missing';

    public function __construct(
        private readonly PaymentCustomerRepositoryInterface $customerRepository,
        private readonly StripeAdapterFactoryInterface $adapterFactory,
        private readonly CustomerDataSanitizer $sanitizer,
        private readonly ThrowableSummaryInterface $throwableSummary,
        private readonly LoggerInterface $logger,
        private readonly StripeCustomerScopeInterface $scope,
    ) {
    }

    /**
     * @throws StripeCustomerScopeUnknownException when the shop's Stripe account is not known
     */
    public function resolveStripeCustomerId(string $userId, string $email, string $name): string
    {
        $scope = $this->scope->current();

        $scoped = $this->customerRepository->findByUserId($userId, StripeDefinitions::PROVIDER, $scope);
        $scopedId = $scoped?->getPaymentCustomerId();
        $existing = $scopedId !== null && $scopedId !== '' ? $this->existingCustomer($scopedId) : null;
        if ($existing !== null) {
            $this->logger->debug(
                'Reusing existing Stripe Customer',
                ['userId' => $userId, 'customerId' => $existing->id]
            );
            $this->keepEmailCurrent($existing, $email);

            return $existing->id;
        }
        if ($scoped === null) {
            $adopted = $this->adoptExisting($userId, $scope);
            if ($adopted !== null) {
                return $adopted;
            }
        } else {
            $this->logger->warning('Stale Stripe Customer ID, creating new one', [
                'userId' => $userId,
                'staleCustomerId' => $scopedId,
            ]);
        }

        $customerId = $this->createStripeCustomer($userId, $email, $name);
        $now = new DateTimeImmutable();
        if ($scoped !== null) {
            // resource_missing: replaces the customer of THIS scope only.
            $scoped->setPaymentCustomerId($customerId);
            $scoped->setUpdatedAt($now);
            $this->customerRepository->save($scoped);

            return $customerId;
        }

        $record = new PaymentCustomer(
            bin2hex(random_bytes(16)),
            $userId,
            $now,
            $now,
            StripeDefinitions::PROVIDER,
            $scope
        );
        $record->setPaymentCustomerId($customerId);
        try {
            $this->customerRepository->save($record);
        } catch (PaymentCustomerAlreadyExistsException) {
            return $this->winnerOfTheRace($userId, $scope, $customerId);
        }

        return $customerId;
    }

    /**
     * A customer the user already has but that no row of this scope names: the row written before scoping, when Stripe
     * knows its customer in this scope. The one step a phase-2 adapter (customers of the legacy Stripe module) can be
     * placed in front of.
     */
    private function adoptExisting(string $userId, string $scope): ?string
    {
        $preScoping = $this->customerRepository->findPreScoping($userId);
        $customerId = $preScoping?->getPaymentCustomerId();
        if (
            $preScoping === null
            || $customerId === null
            || $customerId === ''
            || $this->existingCustomer($customerId) === null
        ) {
            // A customer unknown here may belong to the other mode or account: the row is left for that scope.
            return null;
        }

        $preScoping->assignScope(StripeDefinitions::PROVIDER, $scope);
        $preScoping->setUpdatedAt(new DateTimeImmutable());
        try {
            $this->customerRepository->save($preScoping);
        } catch (PaymentCustomerAlreadyExistsException) {
            return $this->winnerOfTheRace($userId, $scope, null);
        }
        $this->logger->info('Adopted the Stripe Customer written before scoping', [
            'userId' => $userId,
            'customerId' => $customerId,
            'scope' => $scope,
        ]);

        return $customerId;
    }

    /**
     * Another checkout of the same user stored its customer for this scope first: use that one. The customer this
     * checkout created (if any) is kept in no mapping.
     */
    private function winnerOfTheRace(string $userId, string $scope, ?string $ownCustomerId): string
    {
        $winner = $this->customerRepository
            ->findByUserId($userId, StripeDefinitions::PROVIDER, $scope)
            ?->getPaymentCustomerId();
        if ($winner === null || $winner === '') {
            throw new \RuntimeException(
                'The Stripe Customer row of a parallel checkout disappeared; retry the checkout'
            );
        }
        $this->logger->info('A parallel checkout stored the Stripe Customer first; using it', [
            'userId' => $userId,
            'customerId' => $winner,
            'discardedCustomerId' => $ownCustomerId,
        ]);

        return $winner;
    }

    /**
     * The checkout continues with the customer either way: a failed update leaves the old prefill, never no payment.
     */
    private function keepEmailCurrent(StripeCustomerDto $customer, string $email): void
    {
        $current = $this->sanitizer->sanitize($email, 320);
        if ($current === '' || strcasecmp(trim((string) $customer->email), $current) === 0) {
            return;
        }

        try {
            $this->adapterFactory->getStripeAdapter()->updateStripeCustomer($customer->id, ['email' => $current]);
            $this->logger->info('Stripe Customer e-mail updated to the shop e-mail', ['customerId' => $customer->id]);
        } catch (PaymentAdapterException $e) {
            $this->logger->warning('Could not update the Stripe Customer e-mail; the prefill keeps the old one', [
                'customerId' => $customer->id,
                'errorCode' => $e->getErrorCode(),
            ]);
        }
    }

    private function createStripeCustomer(string $userId, string $email, string $name): string
    {
        $stripeCustomer = $this->adapterFactory->getStripeAdapter()->createStripeCustomer([
            'email' => $this->sanitizer->sanitize($email, 320),
            'name' => $this->sanitizer->sanitize($name),
            'metadata' => ['oxid_user_id' => $userId],
        ]);
        $this->logger->info('Created Stripe Customer', ['userId' => $userId, 'customerId' => $stripeCustomer->id]);

        return $stripeCustomer->id;
    }

    /**
     * Sprint 133 · Story 10 (F10): only Stripe's `resource_missing` proves the
     * customer is gone. This used to catch \Throwable and answer false, so one
     * transient error — a timeout, a 429, a 500 — was read as "stale", a second
     * Stripe Customer was created, and the stored mapping was overwritten. Saved
     * payment methods, mandates and Radar history on the old Customer became
     * unreachable for that user, and the shop could not undo it.
     *
     * Anything that is not a definitive 404 is rethrown, so checkout fails
     * loudly and retryably instead of mutating durable state on a guess.
     */
    private function existingCustomer(string $customerId): ?StripeCustomerDto
    {
        try {
            return $this->adapterFactory->getStripeAdapter()->retrieveStripeCustomer($customerId);
        } catch (PaymentAdapterException $e) {
            if ($e->getErrorCode() === self::STRIPE_ERROR_RESOURCE_MISSING) {
                return null;
            }

            $this->logger->error('Could not verify the Stripe Customer; refusing to assume it is gone', [
                'customerId' => $customerId,
                'errorCode' => $e->getErrorCode(),
                'throwable' => $this->throwableSummary->fromThrowable($e),
            ]);

            throw $e;
        }
    }
}
