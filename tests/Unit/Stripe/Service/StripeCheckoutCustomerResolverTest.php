<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Service;

use OxidEsales\PaymentBase\Logging\ThrowableSummary;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Service\StripeCheckoutCustomerResolver;
use OxidEsales\Payments\Stripe\Service\StripeCustomerServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * STRP-189: the one customer rule of every Stripe Checkout Session (classic, OPC, headless).
 *
 * @since STRP-189
 */
#[CoversClass(StripeCheckoutCustomerResolver::class)]
final class StripeCheckoutCustomerResolverTest extends TestCase
{
    private StripeCustomerServiceInterface&MockObject $customers;

    protected function setUp(): void
    {
        $this->customers = $this->createMock(StripeCustomerServiceInterface::class);
    }

    public function testARegisteredCustomerWithSavedCardsGetsTheCustomerAndTheOffer(): void
    {
        $this->customers->expects($this->once())->method('resolveStripeCustomerId')
            ->with('user_1', 'anna@example.com', 'Anna Nowak')->willReturn('cus_1');

        self::assertSame(
            ['customerId' => 'cus_1', 'savedCards' => true, 'email' => 'anna@example.com'],
            $this->resolver(savedCards: true, emailPrefill: false)->resolve($this->user('hash'), 'user_1')
        );
    }

    public function testAGuestNeverGetsSavedCardsAndWithoutTheEmailSettingNoCustomer(): void
    {
        $this->customers->expects($this->never())->method('resolveStripeCustomerId');

        self::assertSame(
            ['customerId' => null, 'savedCards' => false, 'email' => null],
            $this->resolver(savedCards: true, emailPrefill: false)->resolve($this->user(''), 'user_guest')
        );
    }

    /**
     * STRP-188 / STRP-190: a guest gets the e-mail prefill only - no Stripe customer, so nothing a card could be saved
     * on.
     */
    public function testAGuestWithTheEmailSettingGetsThePrefillButNoStripeCustomer(): void
    {
        $this->customers->expects($this->never())->method('resolveStripeCustomerId');

        self::assertSame(
            ['customerId' => null, 'savedCards' => false, 'email' => 'anna@example.com'],
            $this->resolver(savedCards: true, emailPrefill: true)->resolve($this->user(''), 'user_guest')
        );
    }

    public function testARegisteredCustomerWithTheEmailSettingGetsTheCustomerWithoutSavedCards(): void
    {
        $this->customers->expects($this->once())->method('resolveStripeCustomerId')->willReturn('cus_1');

        self::assertSame(
            ['customerId' => 'cus_1', 'savedCards' => false, 'email' => 'anna@example.com'],
            $this->resolver(savedCards: false, emailPrefill: true)->resolve($this->user('hash'), 'user_1')
        );
    }

    public function testBothSettingsOffMeanNoCustomer(): void
    {
        $this->customers->expects($this->never())->method('resolveStripeCustomerId');

        self::assertSame(
            ['customerId' => null, 'savedCards' => false, 'email' => null],
            $this->resolver(savedCards: false, emailPrefill: false)->resolve($this->user('hash'), 'user_1')
        );
    }

    public function testNoUserOrNoEmailMeansNoCustomer(): void
    {
        $this->customers->expects($this->never())->method('resolveStripeCustomerId');
        $resolver = $this->resolver(savedCards: true, emailPrefill: true);

        self::assertNull($resolver->resolve(null, 'user_1')['customerId']);
        self::assertNull($resolver->resolve($this->user('hash'), '')['customerId']);
        self::assertNull($resolver->resolve($this->user('hash', email: ''), 'user_1')['customerId']);
    }

    public function testAFailureToResolveTheCustomerLetsTheCheckoutContinueWithout(): void
    {
        $this->customers->method('resolveStripeCustomerId')->willThrowException(new \RuntimeException('Stripe 500'));

        self::assertSame(
            ['customerId' => null, 'savedCards' => false, 'email' => null],
            $this->resolver(savedCards: true, emailPrefill: false)->resolve($this->user('hash'), 'user_1')
        );
    }

    public function testAFailureToResolveTheCustomerKeepsTheEmailPrefill(): void
    {
        $this->customers->method('resolveStripeCustomerId')->willThrowException(new \RuntimeException('Stripe 500'));

        self::assertSame(
            ['customerId' => null, 'savedCards' => false, 'email' => 'anna@example.com'],
            $this->resolver(savedCards: true, emailPrefill: true)->resolve($this->user('hash'), 'user_1')
        );
    }

    private function resolver(bool $savedCards, bool $emailPrefill): StripeCheckoutCustomerResolver
    {
        $config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $config->method('areSavedCardsEnabled')->willReturn($savedCards);
        $config->method('shouldProvideCustomerEmail')->willReturn($emailPrefill);

        return new StripeCheckoutCustomerResolver($config, $this->customers, new ThrowableSummary([]), new NullLogger());
    }

    private function user(string $passwordHash, string $email = 'anna@example.com'): object
    {
        return new class ($passwordHash, $email) {
            public function __construct(private readonly string $passwordHash, private readonly string $email)
            {
            }

            public function getFieldData(string $field): ?string
            {
                return match ($field) {
                    'oxusername' => $this->email,
                    'oxfname' => 'Anna',
                    'oxlname' => 'Nowak',
                    'oxpassword' => $this->passwordHash,
                    default => null,
                };
            }
        };
    }
}
