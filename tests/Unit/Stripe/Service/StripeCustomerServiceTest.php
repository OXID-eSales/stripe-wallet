<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service;

use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\PaymentBase\Contract\PaymentCustomer;
use OxidEsales\PaymentBase\Repository\PaymentCustomerAlreadyExistsException;
use OxidEsales\PaymentBase\Repository\PaymentCustomerRepositoryInterface;
use OxidEsales\Payments\Stripe\Adapter\Dto\StripeCustomerDto;
use OxidEsales\Payments\Stripe\Adapter\StripeAdapterInterface;
use OxidEsales\Payments\Stripe\Service\Factory\StripeAdapterFactoryInterface;
use OxidEsales\Payments\Stripe\Service\StripeCustomerService;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScopeInterface;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScopeUnknownException;
use OxidEsales\Payments\Stripe\Service\StripeCustomerServiceInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for StripeCustomerService.
 *
 * Sprint 45: Stripe Customer lifecycle.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\OxidEsales\Payments\Stripe\Service\StripeCustomerService::class)]
#[\PHPUnit\Framework\Attributes\Group('sprint-45')]
class StripeCustomerServiceTest extends TestCase
{
    private PaymentCustomerRepositoryInterface&MockObject $customerRepo;
    private StripeAdapterFactoryInterface&MockObject $adapterFactory;
    private StripeAdapterInterface&MockObject $adapter;
    private StripeCustomerService $service;
    private StripeCustomerScopeInterface&MockObject $scope;

    protected function setUp(): void
    {
        $this->customerRepo = $this->createMock(PaymentCustomerRepositoryInterface::class);
        $this->adapterFactory = $this->createMock(StripeAdapterFactoryInterface::class);
        $this->adapter = $this->createMock(StripeAdapterInterface::class);

        $this->adapterFactory
            ->method('getStripeAdapter')
            ->willReturn($this->adapter);

        $this->scope = $this->createMock(StripeCustomerScopeInterface::class);
        $this->scope->method('current')->willReturn('acct_A:test');

        $this->service = $this->serviceIn($this->scope);
    }

    public function testImplementsInterface(): void
    {
        $this->assertInstanceOf(StripeCustomerServiceInterface::class, $this->service);
    }

    public function testReturnsExistingCustomerId(): void
    {
        $existing = $this->createExistingCustomer('cus_existing_123');

        $this->customerRepo
            ->expects($this->once())
            ->method('findByUserId')
            ->with('user_abc')
            ->willReturn($existing);

        $this->adapter
            ->expects($this->once())
            ->method('retrieveStripeCustomer')
            ->with('cus_existing_123')
            ->willReturn($this->createStripeCustomerObject('cus_existing_123'));

        $this->adapter
            ->expects($this->never())
            ->method('createStripeCustomer');

        $this->customerRepo
            ->expects($this->never())
            ->method('save');

        $result = $this->service->resolveStripeCustomerId('user_abc', 'test@example.com', 'Test User');

        $this->assertSame('cus_existing_123', $result);
    }

    /**
     * STRP-188 (prefill): Stripe Checkout prefills the e-mail of the customer object, which was set only when the
     * customer was created. A customer who changed the e-mail in the shop gets the current one into Stripe first.
     */
    public function testAReusedCustomerGetsTheShopsCurrentEmail(): void
    {
        $this->customerRepo->method('findByUserId')->willReturn($this->createExistingCustomer('cus_existing_123'));
        $this->adapter->method('retrieveStripeCustomer')
            ->willReturn(new StripeCustomerDto(id: 'cus_existing_123', email: 'old@example.com', metadata: []));

        $this->adapter->expects($this->once())->method('updateStripeCustomer')
            ->with('cus_existing_123', ['email' => 'new@example.com'])
            ->willReturn(new StripeCustomerDto(id: 'cus_existing_123', email: 'new@example.com', metadata: []));

        self::assertSame(
            'cus_existing_123',
            $this->service->resolveStripeCustomerId('user_abc', 'new@example.com', 'Test User')
        );
    }

    public function testAReusedCustomerWithTheSameEmailIsNotUpdated(): void
    {
        $this->customerRepo->method('findByUserId')->willReturn($this->createExistingCustomer('cus_existing_123'));
        $this->adapter->method('retrieveStripeCustomer')
            ->willReturn(new StripeCustomerDto(id: 'cus_existing_123', email: 'Anna@Example.com', metadata: []));

        $this->adapter->expects($this->never())->method('updateStripeCustomer');

        $this->service->resolveStripeCustomerId('user_abc', 'anna@example.com', 'Test User');
    }

    public function testAFailedEmailUpdateDoesNotStopTheCheckout(): void
    {
        $this->customerRepo->method('findByUserId')->willReturn($this->createExistingCustomer('cus_existing_123'));
        $this->adapter->method('retrieveStripeCustomer')
            ->willReturn(new StripeCustomerDto(id: 'cus_existing_123', email: 'old@example.com', metadata: []));
        $this->adapter->method('updateStripeCustomer')->willThrowException(new PaymentAdapterException(
            providerName: 'stripe',
            errorCode: 'rate_limit',
            message: 'Too many requests'
        ));

        self::assertSame(
            'cus_existing_123',
            $this->service->resolveStripeCustomerId('user_abc', 'new@example.com', 'Test User')
        );
    }

    public function testCreatesNewCustomerWhenExistingIsStale(): void
    {
        $existing = $this->createExistingCustomer('cus_stale_123');

        $this->customerRepo
            ->expects($this->once())
            ->method('findByUserId')
            ->with('user_abc')
            ->willReturn($existing);

        // Sprint 133 · Story 10 (F10): only Stripe's resource_missing means the
        // customer is really gone. This test used to throw a generic \Exception,
        // which is what allowed ANY error -- a timeout, a 429, a 500 -- to be read
        // as "stale" and to permanently repoint the stored mapping.
        $this->adapter
            ->expects($this->once())
            ->method('retrieveStripeCustomer')
            ->with('cus_stale_123')
            ->willThrowException(new PaymentAdapterException(
                providerName: 'stripe',
                errorCode: 'resource_missing',
                message: 'No such customer'
            ));

        $stripeCustomer = $this->createStripeCustomerObject('cus_new_999');

        $this->adapter
            ->expects($this->once())
            ->method('createStripeCustomer')
            ->willReturn($stripeCustomer);

        $this->customerRepo
            ->expects($this->once())
            ->method('save')
            ->with($this->callback(function (PaymentCustomer $customer) {
                return $customer->getPaymentCustomerId() === 'cus_new_999';
            }));

        $result = $this->service->resolveStripeCustomerId('user_abc', 'test@example.com', 'Test User');

        $this->assertSame('cus_new_999', $result);
    }

    public function testCreatesNewCustomerWhenNotFound(): void
    {
        $this->customerRepo
            ->expects($this->once())
            ->method('findByUserId')
            ->with('user_new')
            ->willReturn(null);

        $stripeCustomer = $this->createStripeCustomerObject('cus_new_456');

        $this->adapter
            ->expects($this->once())
            ->method('createStripeCustomer')
            ->with([
                'email' => 'new@example.com',
                'name' => 'New User',
                'metadata' => ['oxid_user_id' => 'user_new'],
            ])
            ->willReturn($stripeCustomer);

        $this->customerRepo
            ->expects($this->once())
            ->method('save')
            ->with($this->callback(function (PaymentCustomer $customer) {
                return $customer->getPaymentCustomerId() === 'cus_new_456'
                    && $customer->getUserId() === 'user_new';
            }));

        $result = $this->service->resolveStripeCustomerId('user_new', 'new@example.com', 'New User');

        $this->assertSame('cus_new_456', $result);
    }

    public function testUpdatesExistingRecordWithoutPaymentCustomerId(): void
    {
        $existing = $this->createExistingCustomer(null);

        $this->customerRepo
            ->expects($this->once())
            ->method('findByUserId')
            ->with('user_abc')
            ->willReturn($existing);

        $stripeCustomer = $this->createStripeCustomerObject('cus_updated_789');

        $this->adapter
            ->expects($this->once())
            ->method('createStripeCustomer')
            ->willReturn($stripeCustomer);

        $this->customerRepo
            ->expects($this->once())
            ->method('save')
            ->with($this->callback(function (PaymentCustomer $customer) {
                return $customer->getPaymentCustomerId() === 'cus_updated_789'
                    && $customer->getId() === 'existing_id';
            }));

        $result = $this->service->resolveStripeCustomerId('user_abc', 'test@example.com', 'Test User');

        $this->assertSame('cus_updated_789', $result);
    }

    public function testPassesCorrectParamsToStripeApi(): void
    {
        $this->customerRepo
            ->method('findByUserId')
            ->willReturn(null);

        $stripeCustomer = $this->createStripeCustomerObject('cus_test');

        $capturedParams = null;
        $this->adapter
            ->expects($this->once())
            ->method('createStripeCustomer')
            ->willReturnCallback(function (array $params) use (&$capturedParams, $stripeCustomer) {
                $capturedParams = $params;
                return $stripeCustomer;
            });

        $this->customerRepo->method('save');

        $this->service->resolveStripeCustomerId('user_xyz', 'john@example.com', 'John Doe');

        $this->assertNotNull($capturedParams);
        $this->assertSame('john@example.com', $capturedParams['email']);
        $this->assertSame('John Doe', $capturedParams['name']);
        $this->assertSame('user_xyz', $capturedParams['metadata']['oxid_user_id']);
    }


    public function testTransientApiErrorIsRethrownAndTheMappingIsLeftAlone(): void
    {
        $existing = $this->createExistingCustomer('cus_live_123');

        $this->customerRepo->method('findByUserId')->willReturn($existing);

        $this->adapter
            ->method('retrieveStripeCustomer')
            ->willThrowException(new PaymentAdapterException(
                providerName: 'stripe',
                errorCode: 'api_connection_error',
                message: 'Network unreachable'
            ));

        // A blip must not create a duplicate Stripe Customer, and must not
        // overwrite the stored mapping -- that loses saved payment methods,
        // mandates and Radar history for this user, irreversibly.
        $this->adapter->expects($this->never())->method('createStripeCustomer');
        $this->customerRepo->expects($this->never())->method('save');

        $this->expectException(PaymentAdapterException::class);

        $this->service->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B');
    }

    public function testGenericThrowableIsAlsoRethrown(): void
    {
        $existing = $this->createExistingCustomer('cus_live_456');
        $this->customerRepo->method('findByUserId')->willReturn($existing);

        $this->adapter
            ->method('retrieveStripeCustomer')
            ->willThrowException(new \RuntimeException('boom'));

        $this->adapter->expects($this->never())->method('createStripeCustomer');

        $this->expectException(\RuntimeException::class);

        $this->service->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B');
    }

    // --- stripe-saved-cards (STRP-188) UC-05: the mapping is kept per Stripe scope ---

    public function testTheMappingIsLookedUpForStripeInTheActiveScope(): void
    {
        $this->customerRepo->expects($this->once())->method('findByUserId')
            ->with('user_abc', 'stripe', 'acct_A:test')
            ->willReturn($this->scopedCustomer('cus_test_scope', 'acct_A:test'));
        $this->adapter->method('retrieveStripeCustomer')->willReturn($this->createStripeCustomerObject('cus_test_scope'));
        $this->adapter->expects($this->never())->method('createStripeCustomer');

        $this->assertSame('cus_test_scope', $this->service->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B'));
    }

    public function testAnotherScopeGetsItsOwnRowAndLeavesTheFirstOneAlone(): void
    {
        $this->customerRepo->method('findByUserId')->willReturn(null);
        $this->customerRepo->method('findPreScoping')->willReturn(null);
        $this->adapter->method('createStripeCustomer')->willReturn($this->createStripeCustomerObject('cus_live_new'));
        $this->customerRepo->expects($this->once())->method('save')->with($this->callback(
            fn (PaymentCustomer $c): bool => $c->getProvider() === 'stripe'
                && $c->getScope() === 'acct_A:live'
                && $c->getPaymentCustomerId() === 'cus_live_new'
                && $c->getId() !== 'existing_id'
        ));

        $result = $this->serviceIn($this->scopeOf('acct_A:live'))->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B');

        $this->assertSame('cus_live_new', $result);
    }

    public function testACustomerWrittenBeforeScopingIsAdoptedWhenStripeKnowsItHere(): void
    {
        $preScoping = $this->createExistingCustomer('cus_before');
        $this->customerRepo->method('findByUserId')->willReturn(null);
        $this->customerRepo->method('findPreScoping')->with('user_abc')->willReturn($preScoping);
        $this->adapter->method('retrieveStripeCustomer')->with('cus_before')->willReturn($this->createStripeCustomerObject('cus_before'));
        $this->adapter->expects($this->never())->method('createStripeCustomer');
        $this->customerRepo->expects($this->once())->method('save')->with($this->callback(
            fn (PaymentCustomer $c): bool => $c->getId() === 'existing_id' && $c->getProvider() === 'stripe' && $c->getScope() === 'acct_A:test'
        ));

        $this->assertSame('cus_before', $this->service->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B'));
    }

    public function testACustomerWrittenBeforeScopingButUnknownHereIsLeftForItsOwnScope(): void
    {
        $preScoping = $this->createExistingCustomer('cus_other_mode');
        $this->customerRepo->method('findByUserId')->willReturn(null);
        $this->customerRepo->method('findPreScoping')->willReturn($preScoping);
        $this->adapter->method('retrieveStripeCustomer')->willThrowException(
            new PaymentAdapterException(providerName: 'stripe', errorCode: 'resource_missing', message: 'No such customer')
        );
        $this->adapter->method('createStripeCustomer')->willReturn($this->createStripeCustomerObject('cus_fresh'));
        $this->customerRepo->expects($this->once())->method('save')->with($this->callback(
            fn (PaymentCustomer $c): bool => $c->getId() !== 'existing_id' && $c->getScope() === 'acct_A:test'
        ));

        $this->assertSame('cus_fresh', $this->service->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B'));
        $this->assertTrue($preScoping->isPreScoping());
        $this->assertSame('cus_other_mode', $preScoping->getPaymentCustomerId());
    }

    public function testWithoutAKnownAccountNoCustomerIsCreatedOrStored(): void
    {
        $unknown = $this->createMock(StripeCustomerScopeInterface::class);
        $unknown->method('current')->willThrowException(new StripeCustomerScopeUnknownException('no account'));
        $this->adapter->expects($this->never())->method('createStripeCustomer');
        $this->customerRepo->expects($this->never())->method('save');

        $this->expectException(StripeCustomerScopeUnknownException::class);

        $this->serviceIn($unknown)->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B');
    }

    public function testAParallelCheckoutThatStoredItsCustomerFirstWins(): void
    {
        $this->customerRepo->method('findByUserId')->willReturnOnConsecutiveCalls(
            null,
            $this->scopedCustomer('cus_winner', 'acct_A:test')
        );
        $this->customerRepo->method('findPreScoping')->willReturn(null);
        $this->adapter->method('createStripeCustomer')->willReturn($this->createStripeCustomerObject('cus_loser'));
        $this->customerRepo->method('save')->willThrowException(
            new PaymentCustomerAlreadyExistsException('user_abc', 'stripe', 'acct_A:test')
        );

        $this->assertSame('cus_winner', $this->service->resolveStripeCustomerId('user_abc', 'a@b.c', 'A B'));
    }

    private function serviceIn(StripeCustomerScopeInterface $scope): StripeCustomerService
    {
        return new StripeCustomerService(
            $this->customerRepo,
            $this->adapterFactory,
            new \OxidEsales\Payments\Stripe\Service\CustomerDataSanitizer(),
            new \OxidEsales\PaymentBase\Logging\ThrowableSummary([]),
            new \Psr\Log\NullLogger(),
            $scope
        );
    }

    private function scopeOf(string $value): StripeCustomerScopeInterface
    {
        $scope = $this->createMock(StripeCustomerScopeInterface::class);
        $scope->method('current')->willReturn($value);

        return $scope;
    }

    private function scopedCustomer(string $paymentCustomerId, string $scope): PaymentCustomer
    {
        $now = new \DateTimeImmutable();
        $customer = new PaymentCustomer('scoped_id', 'user_abc', $now, $now, 'stripe', $scope);
        $customer->setPaymentCustomerId($paymentCustomerId);

        return $customer;
    }

    private function createExistingCustomer(?string $paymentCustomerId): PaymentCustomer
    {
        $customer = new PaymentCustomer(
            'existing_id',
            'user_abc',
            new \DateTimeImmutable(),
            new \DateTimeImmutable()
        );
        if ($paymentCustomerId !== null) {
            $customer->setPaymentCustomerId($paymentCustomerId);
        }
        return $customer;
    }

    private function createStripeCustomerObject(string $id): StripeCustomerDto
    {
        return new StripeCustomerDto(id: $id, email: null, metadata: []);
    }
}
