<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service\LegacyCustomer;

use DateTimeImmutable;
use OxidEsales\PaymentBase\Contract\PaymentCustomer;
use OxidEsales\PaymentBase\Repository\PaymentCustomerAlreadyExistsException;
use OxidEsales\PaymentBase\Repository\PaymentCustomerRepositoryInterface;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerAdopter;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerCandidate;
use OxidEsales\Payments\Stripe\Service\LegacyCustomer\LegacyCustomerOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * STRP-188 phase 2: a confirmed customer id enters the scoped mapping; whatever a checkout wrote meanwhile wins.
 */
#[CoversClass(LegacyCustomerAdopter::class)]
final class LegacyCustomerAdopterTest extends TestCase
{
    private const SCOPE = 'acct_1:live';

    private PaymentCustomerRepositoryInterface&MockObject $repository;
    private LegacyCustomerAdopter $adopter;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(PaymentCustomerRepositoryInterface::class);
        $this->adopter = new LegacyCustomerAdopter($this->repository);
    }

    public function testAdopt_LegacyModuleId_InsertsAScopedRow(): void
    {
        $saved = null;
        $this->repository->expects($this->once())->method('save')->willReturnCallback(
            static function (PaymentCustomer $row) use (&$saved): void {
                $saved = $row;
            }
        );

        $status = $this->adopter->adopt($this->legacy('u1', 'cus_A'), self::SCOPE);

        $this->assertSame(LegacyCustomerOutcome::MIGRATED, $status);
        $this->assertInstanceOf(PaymentCustomer::class, $saved);
        $this->assertSame(['u1', 'stripe', self::SCOPE, 'cus_A'], [
            $saved->getUserId(),
            $saved->getProvider(),
            $saved->getScope(),
            $saved->getPaymentCustomerId(),
        ]);
    }

    public function testAdopt_RowOfTheScopeWrittenMeanwhile_IsAlreadyMappedAndNotOverwritten(): void
    {
        $this->repository->method('save')->willThrowException(
            new PaymentCustomerAlreadyExistsException('u1', 'stripe', self::SCOPE)
        );

        $this->assertSame(
            LegacyCustomerOutcome::ALREADY_MAPPED,
            $this->adopter->adopt($this->legacy('u1', 'cus_A'), self::SCOPE)
        );
    }

    public function testAdopt_PreScopingRow_IsAssignedTheScopeInPlace(): void
    {
        $row = $this->preScopingRow('u2', 'cus_B');
        $this->repository->method('findPreScoping')->with('u2')->willReturn($row);
        $this->repository->expects($this->once())->method('save')->with($row);

        $status = $this->adopter->adopt($this->preScoping('u2', 'cus_B'), self::SCOPE);

        $this->assertSame(LegacyCustomerOutcome::MIGRATED, $status);
        $this->assertSame(['row-u2', 'stripe', self::SCOPE], [$row->getId(), $row->getProvider(), $row->getScope()]);
    }

    public function testAdopt_PreScopingRowAdoptedOrChangedSinceTheBatchWasRead_IsLeftAlone(): void
    {
        $this->repository->method('findPreScoping')->willReturnOnConsecutiveCalls(
            null,
            $this->preScopingRow('u2', 'cus_OTHER')
        );
        $this->repository->expects($this->never())->method('save');

        $this->assertSame(LegacyCustomerOutcome::ALREADY_MAPPED, $this->adopter->adopt($this->preScoping('u2', 'cus_B'), self::SCOPE));
        $this->assertSame(LegacyCustomerOutcome::ALREADY_MAPPED, $this->adopter->adopt($this->preScoping('u2', 'cus_B'), self::SCOPE));
    }

    private function legacy(string $userId, string $customerId): LegacyCustomerCandidate
    {
        return new LegacyCustomerCandidate(LegacyCustomerCandidate::ORIGIN_LEGACY_MODULE, $userId, $customerId);
    }

    private function preScoping(string $userId, string $customerId): LegacyCustomerCandidate
    {
        return new LegacyCustomerCandidate(LegacyCustomerCandidate::ORIGIN_PRE_SCOPING, $userId, $customerId);
    }

    private function preScopingRow(string $userId, string $customerId): PaymentCustomer
    {
        $row = new PaymentCustomer('row-' . $userId, $userId, new DateTimeImmutable(), new DateTimeImmutable());
        $row->setPaymentCustomerId($customerId);

        return $row;
    }
}
