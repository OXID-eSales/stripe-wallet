<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service\LegacyCustomer;

use DateTimeImmutable;
use OxidEsales\PaymentBase\Contract\PaymentCustomer;
use OxidEsales\PaymentBase\Repository\PaymentCustomerAlreadyExistsException;
use OxidEsales\PaymentBase\Repository\PaymentCustomerRepositoryInterface;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;

/**
 * Writes one confirmed customer id into the scoped mapping. A row the live checkout wrote for the same user and scope
 * in the meantime always wins (unique key (user, provider, scope)): the candidate is then ALREADY_MAPPED, nothing is
 * overwritten. Each write commits on its own - no transaction is held open across a batch on a running shop.
 */
class LegacyCustomerAdopter
{
    public function __construct(
        private readonly PaymentCustomerRepositoryInterface $customerRepository
    ) {
    }

    /**
     * @return string LegacyCustomerOutcome::MIGRATED or LegacyCustomerOutcome::ALREADY_MAPPED
     */
    public function adopt(LegacyCustomerCandidate $candidate, string $scope): string
    {
        try {
            return $candidate->origin === LegacyCustomerCandidate::ORIGIN_PRE_SCOPING
                ? $this->assignScope($candidate, $scope)
                : $this->insert($candidate, $scope);
        } catch (PaymentCustomerAlreadyExistsException) {
            return LegacyCustomerOutcome::ALREADY_MAPPED;
        }
    }

    /**
     * The same step the checkout's lazy adoption takes
     * ({@see \OxidEsales\Payments\Stripe\Service\StripeCustomerService}): the pre-scoping row becomes the row of
     * this scope, its id and saved data stay.
     */
    private function assignScope(LegacyCustomerCandidate $candidate, string $scope): string
    {
        $row = $this->customerRepository->findPreScoping($candidate->userId);
        if ($row === null || $row->getPaymentCustomerId() !== $candidate->customerId) {
            // Adopted by a checkout (or changed) since the batch was read.
            return LegacyCustomerOutcome::ALREADY_MAPPED;
        }
        $row->assignScope(StripeDefinitions::PROVIDER, $scope);
        $row->setUpdatedAt(new DateTimeImmutable());
        $this->customerRepository->save($row);

        return LegacyCustomerOutcome::MIGRATED;
    }

    /**
     * A new row; the legacy module's column is left as it is (history, and the way back).
     */
    private function insert(LegacyCustomerCandidate $candidate, string $scope): string
    {
        $now = new DateTimeImmutable();
        $row = new PaymentCustomer(
            bin2hex(random_bytes(16)),
            $candidate->userId,
            $now,
            $now,
            StripeDefinitions::PROVIDER,
            $scope
        );
        $row->setPaymentCustomerId($candidate->customerId);
        $this->customerRepository->save($row);

        return LegacyCustomerOutcome::MIGRATED;
    }
}
