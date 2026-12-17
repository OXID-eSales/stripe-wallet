<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service;

use OxidEsales\PaymentBase\Contract\BasketSnapshot;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\EventSystem\EventDispatcher;
use OxidEsales\PaymentBase\EventSystem\EventListenerProvider;
use OxidEsales\PaymentBase\Logging\ThrowableSummary;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\Payments\Stripe\Adapter\Dto\StripeCheckoutSessionDto;
use OxidEsales\Payments\Stripe\Adapter\StripeAdapterInterface;
use OxidEsales\Payments\Stripe\Core\CheckoutEmailFingerprint;
use OxidEsales\Payments\Stripe\Service\CheckoutSessionService;
use OxidEsales\Payments\Stripe\Service\Factory\StripeAdapterFactoryInterface;
use OxidEsales\Payments\Stripe\Service\LanguageResolverInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * stripe-saved-cards UC-02..UC-04: with saved cards ON the session lets a known customer save and remove cards and shows
 * only the cards Stripe may redisplay (its default, `always`); a customer without saved cards is e-mail prefill only.
 *
 * @since stripe-saved-cards v1.0.0
 */
#[CoversClass(CheckoutSessionService::class)]
final class CheckoutSessionServiceSavedCardsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $params = [];

    public function testWithSavedCardsACustomerCanSaveAndRemoveCards(): void
    {
        $this->createSession('cus_1', savedCards: true);

        self::assertSame('cus_1', $this->params['customer']);
        self::assertSame(
            ['payment_method_save' => 'enabled', 'payment_method_remove' => 'enabled'],
            $this->params['saved_payment_method_options']
        );
    }

    public function testOnlyCardsStripeMayRedisplayAreShown(): void
    {
        $this->createSession('cus_1', savedCards: true);

        self::assertArrayNotHasKey('allow_redisplay_filters', $this->params['saved_payment_method_options']);
    }

    public function testACustomerWithoutSavedCardsIsEmailPrefillOnly(): void
    {
        $this->createSession('cus_1', savedCards: false);

        self::assertSame('cus_1', $this->params['customer']);
        self::assertArrayNotHasKey('saved_payment_method_options', $this->params);
    }

    public function testWithoutACustomerThereIsNothingToSave(): void
    {
        $this->createSession(null, savedCards: true);

        self::assertArrayNotHasKey('customer', $this->params);
        self::assertArrayNotHasKey('saved_payment_method_options', $this->params);
    }

    /**
     * STRP-188 / STRP-190: a guest's session prefills the shop e-mail without a Stripe customer.
     */
    public function testAGuestSessionPrefillsTheEmailWithoutACustomer(): void
    {
        $this->createSession(null, savedCards: false, customerEmail: 'guest@example.com');

        self::assertSame('guest@example.com', $this->params['customer_email']);
        self::assertArrayNotHasKey('customer', $this->params);
        self::assertArrayNotHasKey('saved_payment_method_options', $this->params);
    }

    public function testACustomerSessionNeverAlsoCarriesCustomerEmail(): void
    {
        $this->createSession('cus_1', savedCards: true, customerEmail: 'anna@example.com');

        self::assertSame('cus_1', $this->params['customer']);
        self::assertArrayNotHasKey('customer_email', $this->params);
    }

    public function testTheSessionRemembersWhichEmailItWasMadeFor(): void
    {
        $this->createSession('cus_1', savedCards: true, customerEmail: 'Anna@Example.com ');

        self::assertSame(
            CheckoutEmailFingerprint::of('anna@example.com'),
            $this->params['metadata'][CheckoutEmailFingerprint::METADATA_KEY]
        );
        self::assertStringNotContainsString('anna', $this->params['metadata'][CheckoutEmailFingerprint::METADATA_KEY]);
    }

    public function testASessionWithoutAnEmailHasNoFingerprint(): void
    {
        $this->createSession(null, savedCards: false);

        self::assertArrayNotHasKey(CheckoutEmailFingerprint::METADATA_KEY, $this->params['metadata']);
        self::assertArrayNotHasKey('customer_email', $this->params);
    }

    private function createSession(?string $customerId, bool $savedCards, ?string $customerEmail = null): void
    {
        $adapter = $this->createMock(StripeAdapterInterface::class);
        $adapter->method('createCheckoutSession')->willReturnCallback(function (array $params): StripeCheckoutSessionDto {
            $this->params = $params;

            return new StripeCheckoutSessionDto(
                id: 'cs_1',
                paymentStatus: 'unpaid',
                paymentIntentId: '',
                paymentIntentStatus: 'unknown',
                metadata: [],
                amountTotal: 0,
                currency: 'eur',
                url: 'https://checkout.stripe.com/c/pay/cs_1',
                clientSecret: null,
            );
        });
        $factory = $this->createMock(StripeAdapterFactoryInterface::class);
        $factory->method('getStripeAdapter')->willReturn($adapter);
        $contracts = $this->createMock(ContractRepositoryInterface::class);
        $contracts->method('findById')->willReturn($this->createMock(PaymentContractInterface::class));

        $service = new CheckoutSessionService(
            $factory,
            $contracts,
            new ThrowableSummary([]),
            new NullLogger(),
            new EventDispatcher(new EventListenerProvider([])),
            $this->createStub(LanguageResolverInterface::class)
        );

        $service->createSession(
            contractId: 'contract_1',
            basketSnapshot: BasketSnapshot::fromArray([
                'items' => [['title' => 'Product', 'unitPrice' => 10.0, 'quantity' => 1]],
                'discounts' => [],
                'totalGross' => 10.0,
                'totalNet' => 8.4,
                'totalVat' => 1.6,
                'currency' => 'EUR',
            ]),
            successUrl: 'https://shop.example/success',
            cancelUrl: 'https://shop.example/cancel',
            stripeCustomerId: $customerId,
            savedCards: $savedCards,
            customerEmail: $customerEmail,
        );
    }
}
