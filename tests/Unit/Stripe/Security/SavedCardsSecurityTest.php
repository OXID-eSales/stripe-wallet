<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Security;

use DateTimeImmutable;
use OxidEsales\PaymentBase\Adapter\ShopAdapterInterface;
use OxidEsales\PaymentBase\Checkout\Return\ContractReturnTokenServiceInterface;
use OxidEsales\PaymentBase\Contract\BasketSnapshot;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Contract\PaymentCustomer;
use OxidEsales\PaymentBase\EventSystem\Event\EventContext;
use OxidEsales\PaymentBase\Logging\ThrowableSummary;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\Repository\PaymentCustomerRepositoryInterface;
use OxidEsales\PaymentBase\Service\FileLoggerInterface;
use OxidEsales\PaymentBase\Service\IframeCheckoutSettingsInterface;
use OxidEsales\Payments\Stripe\Adapter\Dto\StripeCustomerDto;
use OxidEsales\Payments\Stripe\Adapter\StripeAdapterInterface;
use OxidEsales\Payments\Stripe\EventSystem\Event\StripeCheckoutSessionRequestEvent;
use OxidEsales\Payments\Stripe\EventSystem\Handler\StripeCheckoutSessionHandler;
use OxidEsales\Payments\Stripe\Service\CheckoutSessionServiceInterface;
use OxidEsales\Payments\Stripe\Service\CustomerDataSanitizer;
use OxidEsales\Payments\Stripe\Service\Factory\StripeAdapterFactoryInterface;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Service\Result\CheckoutSessionResult;
use OxidEsales\Payments\Stripe\Service\ShopStripeAccountInterface;
use OxidEsales\Payments\Stripe\Service\StripeCheckoutCustomerResolver;
use OxidEsales\Payments\Stripe\Service\StripeCustomerScope;
use OxidEsales\Payments\Stripe\Service\StripeCustomerService;
use OxidEsales\Payments\Stripe\Service\StripeCustomerServiceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * stripe-saved-cards (STRP-188) trust boundaries: a Stripe customer — and with it the shopper's saved cards — is only
 * ever the one of the session user, in the shop's own Stripe account and mode, and never a guest's.
 *
 * @since stripe-saved-cards v1.0.0
 */
final class SavedCardsSecurityTest extends TestCase
{
    public function testAUserOrCustomerNamedByTheRequestNeverReachesTheSession(): void
    {
        $customers = $this->createMock(StripeCustomerServiceInterface::class);
        $customers->expects($this->once())->method('resolveStripeCustomerId')
            ->with('user_session', $this->anything(), $this->anything())->willReturn('cus_session');

        $context = $this->context('user_session', 'hash');
        // What a forged request could carry: none of it is read.
        $context->set('stripeCustomerId', 'cus_attacker');
        $context->set('customer', 'cus_attacker');
        $context->set('customerId', 'cus_attacker');

        self::assertSame('cus_session', $this->customerSentToStripe($customers, $context));
    }

    public function testAGuestNeverTriggersAStripeCustomer(): void
    {
        $customers = $this->createMock(StripeCustomerServiceInterface::class);
        $customers->expects($this->never())->method('resolveStripeCustomerId');

        self::assertNull($this->customerSentToStripe($customers, $this->context('user_guest', '')));
    }

    public function testACustomerOfAnotherAccountIsNeverReturned(): void
    {
        $repository = $this->createMock(PaymentCustomerRepositoryInterface::class);
        $repository->method('findByUserId')->willReturnCallback(
            fn (string $userId, string $provider = '', string $scope = ''): ?PaymentCustomer
                => $scope === 'acct_B:live' ? $this->row($userId, 'cus_of_account_b', $scope) : null
        );
        $repository->method('findPreScoping')->willReturn(null);

        $resolved = $this->customerService($repository, 'acct_A', 'cus_new_on_a')->resolveStripeCustomerId('user_1', 'a@b.c', 'A B');

        self::assertSame('cus_new_on_a', $resolved);
    }

    public function testAnotherUsersCustomerIsNeverReturned(): void
    {
        $repository = $this->createMock(PaymentCustomerRepositoryInterface::class);
        $repository->method('findByUserId')->willReturnCallback(
            fn (string $userId, string $provider = '', string $scope = ''): ?PaymentCustomer
                => $userId === 'user_a' ? $this->row($userId, 'cus_of_user_a', $scope) : null
        );
        $repository->method('findPreScoping')->willReturn(null);

        $resolved = $this->customerService($repository, 'acct_A', 'cus_new_for_b')->resolveStripeCustomerId('user_b', 'b@b.c', 'B B');

        self::assertSame('cus_new_for_b', $resolved);
    }

    private function customerSentToStripe(StripeCustomerServiceInterface $customers, EventContext $context): ?string
    {
        $config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $config->method('areSavedCardsEnabled')->willReturn(true);
        $config->method('shouldProvideCustomerEmail')->willReturn(false);
        $sessions = $this->createMock(CheckoutSessionServiceInterface::class);
        $sessions->method('buildSuccessUrl')->willReturn('https://shop.example/success');
        $sent = null;
        $sessions->method('createSession')->willReturnCallback(function () use (&$sent): CheckoutSessionResult {
            $sent = func_get_args()[8] ?? null;

            return CheckoutSessionResult::success('cs_1', 'https://checkout.stripe.com/c/pay/cs_1');
        });
        $shop = $this->createMock(ShopAdapterInterface::class);
        $shop->method('getShopId')->willReturn('1');
        $shop->method('getShopUrl')->willReturn('https://shop.example/');
        $tokens = $this->createMock(ContractReturnTokenServiceInterface::class);
        $tokens->method('generateToken')->willReturn('token');

        (new StripeCheckoutSessionHandler(
            $sessions,
            $this->createMock(ContractRepositoryInterface::class),
            $tokens,
            $shop,
            new StripeCheckoutCustomerResolver($config, $customers, new ThrowableSummary([]), new NullLogger()),
            $this->createStub(FileLoggerInterface::class),
            $this->createStub(IframeCheckoutSettingsInterface::class)
        ))->handle(new StripeCheckoutSessionRequestEvent($context));

        return $sent;
    }

    private function context(string $userId, string $passwordHash): EventContext
    {
        $contract = $this->createMock(PaymentContractInterface::class);
        $contract->method('getId')->willReturn('contract_1');
        $contract->method('getBasketSnapshot')->willReturn(BasketSnapshot::fromArray([
            'items' => [['title' => 'Product', 'unitPrice' => 10.0, 'quantity' => 1]],
            'discounts' => [],
            'totalGross' => 10.0,
            'totalNet' => 8.4,
            'totalVat' => 1.6,
            'currency' => 'EUR',
        ]));
        $context = new EventContext(['shopId' => 1, 'userId' => $userId, 'lang' => 0]);
        $context->setContract($contract);
        $context->set('user', new class ($passwordHash) {
            public function __construct(private readonly string $passwordHash)
            {
            }

            public function getFieldData(string $field): ?string
            {
                return match ($field) {
                    'oxusername' => 'shopper@example.com',
                    'oxpassword' => $this->passwordHash,
                    default => null,
                };
            }
        });

        return $context;
    }

    private function customerService(PaymentCustomerRepositoryInterface $repository, string $account, string $created): StripeCustomerService
    {
        $adapter = $this->createMock(StripeAdapterInterface::class);
        $adapter->method('retrieveStripeCustomer')->willReturnCallback(
            static fn (string $id): StripeCustomerDto => new StripeCustomerDto(id: $id, email: null, metadata: [])
        );
        $adapter->method('createStripeCustomer')->willReturn(new StripeCustomerDto(id: $created, email: null, metadata: []));
        $factory = $this->createMock(StripeAdapterFactoryInterface::class);
        $factory->method('getStripeAdapter')->willReturn($adapter);
        $shopAccount = $this->createMock(ShopStripeAccountInterface::class);
        $shopAccount->method('id')->willReturn($account);
        $config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $config->method('isTestMode')->willReturn(false);

        return new StripeCustomerService(
            $repository,
            $factory,
            new CustomerDataSanitizer(),
            new ThrowableSummary([]),
            new NullLogger(),
            new StripeCustomerScope($shopAccount, $config)
        );
    }

    private function row(string $userId, string $customerId, string $scope): PaymentCustomer
    {
        $now = new DateTimeImmutable();
        $row = new PaymentCustomer('row_' . $customerId, $userId, $now, $now, 'stripe', $scope);
        $row->setPaymentCustomerId($customerId);

        return $row;
    }
}
