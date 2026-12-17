<?php

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\EventSystem\Handler;

use OxidEsales\PaymentBase\Adapter\ShopAdapterInterface;
use OxidEsales\PaymentBase\Service\IframeCheckoutSettingsInterface;
use OxidEsales\Payments\Stripe\EventSystem\Handler\StripeCheckoutSessionHandler;
use OxidEsales\Payments\Stripe\EventSystem\Event\StripeCheckoutSessionRequestEvent;
use OxidEsales\Payments\Stripe\Service\CheckoutSessionServiceInterface;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Service\StripeCustomerServiceInterface;
use OxidEsales\Payments\Stripe\Service\Result\CheckoutSessionResult;
use OxidEsales\PaymentBase\EventSystem\Event\EventContext;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Contract\BasketSnapshot;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\Checkout\Return\ContractReturnTokenServiceInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for StripeCheckoutSessionHandler.
 *
 * Sprint 21: Refactored tests for handler with CheckoutSessionService delegation.
 * Sprint 20: Tests updated to include ShopAdapterInterface mock.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\OxidEsales\Payments\Stripe\EventSystem\Handler\StripeCheckoutSessionHandler::class)]
class StripeCheckoutSessionHandlerTest extends TestCase
{
    private CheckoutSessionServiceInterface&MockObject $checkoutSessionService;
    private ContractRepositoryInterface&MockObject $contractRepository;
    private ContractReturnTokenServiceInterface&MockObject $tokenService;
    private ShopAdapterInterface&MockObject $shopAdapter;
    private StripeCustomerServiceInterface&MockObject $customerService;
    private ModuleConfigurationServiceInterface&MockObject $config;

    protected function setUp(): void
    {
        $this->checkoutSessionService = $this->createMock(CheckoutSessionServiceInterface::class);
        $this->contractRepository = $this->createMock(ContractRepositoryInterface::class);
        $this->tokenService = $this->createMock(ContractReturnTokenServiceInterface::class);
        $this->shopAdapter = $this->createMock(ShopAdapterInterface::class);
        $this->customerService = $this->createMock(StripeCustomerServiceInterface::class);
        $this->config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $this->shopAdapter->method('getShopId')->willReturn('1');
        $this->shopAdapter->method('getShopUrl')->willReturn('https://shop.example.com/');

        // Default: customer email feature disabled
        $this->config->method('shouldProvideCustomerEmail')->willReturn(false);

        // Default token generation behavior
        $this->tokenService
            ->method('generateToken')
            ->willReturnCallback(fn($contractId, $userId = null) => 'token_for_' . $contractId);

        // Default: service builds success URL
        $this->checkoutSessionService
            ->method('buildSuccessUrl')
            ->willReturnCallback(function ($shopUrl, $contractId, $token) {
                return $shopUrl . 'index.php?cl=order&fnc=checkoutSuccess'
                    . '&session_id={CHECKOUT_SESSION_ID}'
                    . '&contract_id=' . urlencode($contractId)
                    . '&contract_token=' . urlencode($token);
            });
    }

    private function createHandler(bool $iframeEnabled = false): StripeCheckoutSessionHandler
    {
        $iframeSettings = $this->createMock(IframeCheckoutSettingsInterface::class);
        $iframeSettings->method('isEnabled')->willReturn($iframeEnabled);

        return new StripeCheckoutSessionHandler(
            $this->checkoutSessionService,
            $this->contractRepository,
            $this->tokenService,
            $this->shopAdapter,
            // STRP-189: the real customer rule over this test's config and customer-service doubles.
            new \OxidEsales\Payments\Stripe\Service\StripeCheckoutCustomerResolver(
                $this->config,
                $this->customerService,
                new \OxidEsales\PaymentBase\Logging\ThrowableSummary([]),
                new \Psr\Log\NullLogger()
            ),
            $this->createStub(\OxidEsales\PaymentBase\Service\FileLoggerInterface::class),
            $iframeSettings
        );
    }

    public function testEmbeddedModeSetsClientSecretAndIframeRenderMode(): void
    {
        $contract = $this->createContractMock('contract_emb');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::embedded('cs_emb', 'cs_emb_secret'));

        $this->createHandler(iframeEnabled: true)->handle($event);

        $this->assertSame('iframe', $context->get('renderMode'));
        $this->assertSame('cs_emb_secret', $context->get('clientSecret'));
    }

    public function testDefaultModeSetsRedirectRenderModeAndNoClientSecret(): void
    {
        $contract = $this->createContractMock('contract_redir');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::success('cs_redir', 'https://checkout.stripe.com/pay/cs_redir'));

        $this->createHandler()->handle($event);

        $this->assertSame('redirect', $context->get('renderMode'));
        $this->assertNull($context->get('clientSecret'));
    }

    public function testHandlerIgnoresNonStripeCheckoutSessionRequestEvent(): void
    {
        $handler = $this->createHandler();

        $otherEvent = new class {
            public function getContext(): EventContext
            {
                return new EventContext([]);
            }
        };

        // Should not throw, just return early
        $this->contractRepository->expects($this->never())->method('save');

        $handler->handle($otherEvent);
    }

    public function testCreatesStripeCheckoutSession(): void
    {
        $contract = $this->createContractMock('contract_123');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::success(
                'cs_test_abc123',
                'https://checkout.stripe.com/pay/cs_test_abc123'
            ));

        $handler = $this->createHandler();

        $this->contractRepository
            ->expects($this->once())
            ->method('save')
            ->with($contract);

        $handler->handle($event);

        $this->assertEquals('cs_test_abc123', $context->get('checkoutSessionId'));
    }

    public function testDelegatesSessionCreationToService(): void
    {
        $basketSnapshot = BasketSnapshot::fromArray([
            'items' => [
                ['title' => 'Product 1', 'unitPrice' => 19.99, 'quantity' => 2],
            ],
            'discounts' => [],
            'totalGross' => 39.98,
            'totalNet' => 33.60,
            'totalVat' => 6.38,
            'currency' => 'EUR',
        ]);

        $contract = $this->createContractMock('contract_xyz', $basketSnapshot);
        $context = $this->createContextWithContract($contract);
        $context->set('shopId', '42');
        $context->set('captureMode', 'manual');
        $event = new StripeCheckoutSessionRequestEvent($context);

        // Verify service is called with correct parameters
        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->with(
                'contract_xyz',
                $basketSnapshot,
                $this->stringContains('checkoutSuccess'),
                $this->stringContains('checkoutCancel'),
                '42',
                'manual'
            )
            ->willReturn(CheckoutSessionResult::success('cs_test_456', 'https://checkout.stripe.com/pay/cs_test_456'));

        $handler = $this->createHandler();
        $handler->handle($event);
    }

    /**
     * Sprint 148 (AW): StripeOrderController puts the shop id into the context as an integer
     * (ControllerRequestHelper::getShopId(): int). The handler read it as a string and took '1'.
     */
    public function testHandle_WhenTheShopIdIsAnIntegerAboveOne_UsesItInTheReturnUrlsAndTheMetadata(): void
    {
        $contract = $this->createContractMock('contract_sub');
        $context = $this->createContextWithContract($contract);
        $context->set('shopId', 2);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService->expects($this->once())->method('buildSuccessUrl')
            ->with($this->anything(), 'contract_sub', $this->anything(), $this->anything(), $this->anything(), 2)
            ->willReturn('https://shop.example.com/index.php?cl=order&fnc=checkoutSuccess&shp=2');
        $this->checkoutSessionService->expects($this->once())->method('createSession')
            ->with(
                'contract_sub',
                $this->anything(),
                $this->anything(),
                $this->stringContains('shp=2'),
                '2',
                $this->anything()
            )
            ->willReturn(CheckoutSessionResult::success('cs_sub', 'https://checkout.stripe.com/pay/cs_sub'));

        $this->createHandler()->handle($event);
    }

    public function testHandle_WhenTheShopIdIsAbsent_FailsAndCreatesNoSession(): void
    {
        $contract = $this->createContractMock('contract_noshop');
        $context = $this->createContextWithContract($contract);
        $context->set('shopId', null);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService->expects($this->never())->method('createSession');

        $this->expectException(\RuntimeException::class);

        $this->createHandler()->handle($event);
    }

    public function testDoesNotCreateOrder(): void
    {
        $contract = $this->createContractMock('contract_789');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::success('cs_test_789', 'https://checkout.stripe.com/pay/cs_test_789'));

        $handler = $this->createHandler();
        $handler->handle($event);

        // Verify no order ID is set in context
        $this->assertNull($context->get('orderId'));
    }

    public function testSetsCheckoutSessionIdInContext(): void
    {
        $contract = $this->createContractMock('contract_context');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::success(
                'cs_test_context123',
                'https://checkout.stripe.com/pay/cs_test_context123'
            ));

        $handler = $this->createHandler();
        $handler->handle($event);

        $this->assertEquals('cs_test_context123', $context->get('checkoutSessionId'));
        $this->assertEquals('https://checkout.stripe.com/pay/cs_test_context123', $context->get('checkoutUrl'));
    }

    public function testStoresSessionIdInContract(): void
    {
        $contract = $this->createContractMock('contract_store');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::success(
                'cs_test_store456',
                'https://checkout.stripe.com/pay/cs_test_store456'
            ));

        // setProvider is used to store session ID as providerOrderId
        $contract->expects($this->once())
            ->method('setProvider')
            ->with('stripe', 'cs_test_store456', $this->anything());

        $handler = $this->createHandler();
        $handler->handle($event);
    }

    public function testReturnsCorrectHandledEventClass(): void
    {
        $this->assertEquals(
            StripeCheckoutSessionRequestEvent::class,
            StripeCheckoutSessionHandler::getHandledEventClass()
        );
    }

    public function testUsesCaptureModeFromContext(): void
    {
        $contract = $this->createContractMock('contract_capture');
        $context = $this->createContextWithContract($contract);
        $context->set('captureMode', 'manual');
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                'manual'
            )
            ->willReturn(CheckoutSessionResult::success('cs_test_capture', 'https://checkout.stripe.com/pay/cs_test_capture'));

        $handler = $this->createHandler();
        $handler->handle($event);
    }

    public function testThrowsExceptionWhenContractMissing(): void
    {
        $context = new EventContext([]);
        // Contract is NOT set
        $event = new StripeCheckoutSessionRequestEvent($context);

        $handler = $this->createHandler();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Contract not found in context');

        $handler->handle($event);
    }

    public function testThrowsExceptionWhenSessionCreationFails(): void
    {
        $contract = $this->createContractMock('contract_fail');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->checkoutSessionService
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::failure('Invalid API key', 'invalid_api_key'));

        $handler = $this->createHandler();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to create checkout session: Invalid API key');

        $handler->handle($event);
    }

    // =========================================================================
    // Contract Token in URL Tests (Sprint 1 - Session Restoration)
    // =========================================================================

    public function testSuccessUrlContainsContractToken(): void
    {
        $contract = $this->createContractMock('contract_token_test');
        $context = $this->createContextWithContract($contract);
        $context->set('shopUrl', 'https://shop.example.com/');
        $event = new StripeCheckoutSessionRequestEvent($context);

        // Capture the success URL passed to service
        $capturedSuccessUrl = null;
        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function ($successUrl) use (&$capturedSuccessUrl) {
                    $capturedSuccessUrl = $successUrl;
                    return true;
                }),
                $this->anything(),
                $this->anything(),
                $this->anything()
            )
            ->willReturn(CheckoutSessionResult::success('cs_test_token', 'https://checkout.stripe.com/pay/cs_test_token'));

        $handler = $this->createHandler();
        $handler->handle($event);

        // Assert success URL contains contract_token
        $this->assertNotNull($capturedSuccessUrl);
        $this->assertStringContainsString('contract_token=', $capturedSuccessUrl);
        $this->assertStringContainsString('token_for_contract_token_test', $capturedSuccessUrl);
    }

    public function testSuccessUrlContainsContractId(): void
    {
        $contract = $this->createContractMock('contract_id_in_url');
        $context = $this->createContextWithContract($contract);
        $context->set('shopUrl', 'https://shop.example.com/');
        $event = new StripeCheckoutSessionRequestEvent($context);

        $capturedSuccessUrl = null;
        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function ($successUrl) use (&$capturedSuccessUrl) {
                    $capturedSuccessUrl = $successUrl;
                    return true;
                }),
                $this->anything(),
                $this->anything(),
                $this->anything()
            )
            ->willReturn(CheckoutSessionResult::success('cs_test_id', 'https://checkout.stripe.com/pay/cs_test_id'));

        $handler = $this->createHandler();
        $handler->handle($event);

        // Assert success URL contains contract_id
        $this->assertNotNull($capturedSuccessUrl);
        $this->assertStringContainsString('contract_id=contract_id_in_url', $capturedSuccessUrl);
    }

    public function testCancelUrlDoesNotContainToken(): void
    {
        $contract = $this->createContractMock('contract_cancel');
        $context = $this->createContextWithContract($contract);
        $context->set('shopUrl', 'https://shop.example.com/');
        $event = new StripeCheckoutSessionRequestEvent($context);

        $capturedCancelUrl = null;
        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->callback(function ($cancelUrl) use (&$capturedCancelUrl) {
                    $capturedCancelUrl = $cancelUrl;
                    return true;
                }),
                $this->anything(),
                $this->anything()
            )
            ->willReturn(CheckoutSessionResult::success('cs_test_cancel', 'https://checkout.stripe.com/pay/cs_test_cancel'));

        $handler = $this->createHandler();
        $handler->handle($event);

        // Assert cancel URL does NOT contain contract_token
        $this->assertNotNull($capturedCancelUrl);
        $this->assertStringNotContainsString('contract_token', $capturedCancelUrl);
    }

    // =========================================================================
    // Sprint 45: Customer ID Tests
    // =========================================================================

    public function testPassesCustomerIdToServiceWhenFeatureEnabled(): void
    {
        $this->config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $this->config->method('shouldProvideCustomerEmail')->willReturn(true);

        $contract = $this->createContractMock('contract_cust_test');
        $context = $this->createContextWithContract($contract);
        $context->set('userId', 'user_abc');

        // Add user object with getFieldData
        $user = new class {
            /** @param string $field */
            public function getFieldData(string $field): ?string
            {
                return match ($field) {
                    'oxusername' => 'john@example.com',
                    'oxfname' => 'John',
                    'oxlname' => 'Doe',
                    'oxpassword' => 'hash',
                    default => null,
                };
            }
        };
        $context->set('user', $user);

        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->customerService
            ->expects($this->once())
            ->method('resolveStripeCustomerId')
            ->with('user_abc', 'john@example.com', 'John Doe')
            ->willReturn('cus_resolved_123');

        $capturedCustomerId = null;
        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->willReturnCallback(function () use (&$capturedCustomerId) {
                $args = func_get_args();
                $capturedCustomerId = $args[8] ?? null; // 9th param: stripeCustomerId
                return CheckoutSessionResult::success('cs_test', 'https://checkout.stripe.com/pay/cs_test');
            });

        $handler = $this->createHandler();
        $handler->handle($event);

        $this->assertSame('cus_resolved_123', $capturedCustomerId);
    }

    public function testDoesNotResolveCustomerWhenFeatureDisabled(): void
    {
        $contract = $this->createContractMock('contract_no_cust');
        $context = $this->createContextWithContract($contract);
        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->customerService
            ->expects($this->never())
            ->method('resolveStripeCustomerId');

        $this->checkoutSessionService
            ->method('createSession')
            ->willReturn(CheckoutSessionResult::success('cs_test', 'https://checkout.stripe.com/pay/cs_test'));

        $handler = $this->createHandler();
        $handler->handle($event);
    }

    public function testGracefullyHandlesCustomerServiceFailure(): void
    {
        $this->config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $this->config->method('shouldProvideCustomerEmail')->willReturn(true);

        $contract = $this->createContractMock('contract_fail_cust');
        $context = $this->createContextWithContract($contract);
        $context->set('userId', 'user_xyz');

        $user = new class {
            public function getFieldData(string $field): ?string
            {
                return match ($field) {
                    'oxusername' => 'fail@example.com',
                    'oxfname' => 'Fail',
                    'oxlname' => 'User',
                    default => null,
                };
            }
        };
        $context->set('user', $user);

        $event = new StripeCheckoutSessionRequestEvent($context);

        $this->customerService
            ->method('resolveStripeCustomerId')
            ->willThrowException(new \RuntimeException('Stripe API error'));

        $capturedCustomerId = null;
        $this->checkoutSessionService
            ->expects($this->once())
            ->method('createSession')
            ->willReturnCallback(function () use (&$capturedCustomerId) {
                $args = func_get_args();
                $capturedCustomerId = $args[8] ?? null;
                return CheckoutSessionResult::success('cs_test', 'https://checkout.stripe.com/pay/cs_test');
            });

        $handler = $this->createHandler();
        $handler->handle($event);

        // Should proceed with null customer ID (graceful failure)
        $this->assertNull($capturedCustomerId);
    }

    // =========================================================================
    // stripe-saved-cards (STRP-188) UC-02: saved cards for registered customers only
    // =========================================================================

    public function testARegisteredCustomerGetsSavedCardsWithoutTheEmailSetting(): void
    {
        $this->config = $this->savedCardsConfig(savedCards: true, emailPrefill: false);
        $this->customerService->expects($this->once())->method('resolveStripeCustomerId')
            ->with('user_reg', 'reg@example.com', 'Reg User')->willReturn('cus_reg');

        [$customerId, $savedCards] = $this->sessionArgumentsFor($this->userContext('user_reg', 'reg@example.com', 'hash'));

        $this->assertSame('cus_reg', $customerId);
        $this->assertTrue($savedCards);
    }

    public function testAGuestNeverGetsACustomerForSavedCards(): void
    {
        $this->config = $this->savedCardsConfig(savedCards: true, emailPrefill: false);
        $this->customerService->expects($this->never())->method('resolveStripeCustomerId');

        [$customerId, $savedCards] = $this->sessionArgumentsFor($this->userContext('user_guest', 'guest@example.com', ''));

        $this->assertNull($customerId);
        $this->assertFalse($savedCards);
    }

    /**
     * STRP-188 / STRP-190: the guest's e-mail is prefilled without a Stripe customer - nothing a card could be saved on.
     */
    public function testAGuestWithTheEmailSettingGetsThePrefillButNoStripeCustomer(): void
    {
        $this->config = $this->savedCardsConfig(savedCards: true, emailPrefill: true);
        $this->customerService->expects($this->never())->method('resolveStripeCustomerId');

        [$customerId, $savedCards, $email] = $this->sessionArgumentsFor(
            $this->userContext('user_guest', 'guest@example.com', '')
        );

        $this->assertNull($customerId);
        $this->assertFalse($savedCards);
        $this->assertSame('guest@example.com', $email);
    }

    public function testTheEmailSettingAloneOffersNoSavedCards(): void
    {
        $this->config = $this->savedCardsConfig(savedCards: false, emailPrefill: true);
        $this->customerService->method('resolveStripeCustomerId')->willReturn('cus_reg');

        [$customerId, $savedCards] = $this->sessionArgumentsFor($this->userContext('user_reg', 'reg@example.com', 'hash'));

        $this->assertSame('cus_reg', $customerId);
        $this->assertFalse($savedCards);
    }

    public function testAFailureToResolveTheCustomerOffersNoSavedCards(): void
    {
        $this->config = $this->savedCardsConfig(savedCards: true, emailPrefill: false);
        $this->customerService->method('resolveStripeCustomerId')->willThrowException(new \RuntimeException('Stripe 500'));

        [$customerId, $savedCards] = $this->sessionArgumentsFor($this->userContext('user_reg', 'reg@example.com', 'hash'));

        $this->assertNull($customerId);
        $this->assertFalse($savedCards);
    }

    private function savedCardsConfig(bool $savedCards, bool $emailPrefill): ModuleConfigurationServiceInterface&MockObject
    {
        $config = $this->createMock(ModuleConfigurationServiceInterface::class);
        $config->method('areSavedCardsEnabled')->willReturn($savedCards);
        $config->method('shouldProvideCustomerEmail')->willReturn($emailPrefill);

        return $config;
    }

    private function userContext(string $userId, string $email, string $passwordHash): \OxidEsales\PaymentBase\EventSystem\Event\EventContext
    {
        $context = $this->createContextWithContract($this->createContractMock('contract_' . $userId));
        $context->set('userId', $userId);
        $context->set('user', new class ($email, $passwordHash) {
            public function __construct(private readonly string $email, private readonly string $passwordHash)
            {
            }

            public function getFieldData(string $field): ?string
            {
                return match ($field) {
                    'oxusername' => $this->email,
                    'oxfname' => 'Reg',
                    'oxlname' => 'User',
                    'oxpassword' => $this->passwordHash,
                    default => null,
                };
            }
        });

        return $context;
    }

    /**
     * @return array{0: ?string, 1: bool} the customer id and the saved-cards flag the session was asked for
     */
    private function sessionArgumentsFor(\OxidEsales\PaymentBase\EventSystem\Event\EventContext $context): array
    {
        $captured = [null, false, null];
        $this->checkoutSessionService->expects($this->once())->method('createSession')
            ->willReturnCallback(function () use (&$captured) {
                $args = func_get_args();
                $captured = [$args[8] ?? null, $args[10] ?? false, $args[11] ?? null];

                return CheckoutSessionResult::success('cs_test', 'https://checkout.stripe.com/pay/cs_test');
            });

        $this->createHandler()->handle(new StripeCheckoutSessionRequestEvent($context));

        return $captured;
    }

    // --- Helper methods ---

    private function createContractMock(string $contractId, ?BasketSnapshot $snapshot = null): PaymentContractInterface&MockObject
    {
        $contract = $this->createMock(PaymentContractInterface::class);
        $contract->method('getId')->willReturn($contractId);

        if ($snapshot === null) {
            $snapshot = BasketSnapshot::fromArray([
                'items' => [['title' => 'Test', 'unitPrice' => 10.00, 'quantity' => 1]],
                'discounts' => [],
                'totalGross' => 10.00,
                'totalNet' => 8.40,
                'totalVat' => 1.60,
                'currency' => 'EUR',
            ]);
        }

        $contract->method('getBasketSnapshot')->willReturn($snapshot);

        return $contract;
    }

    /**
     * S7 (sprint-114.11a): Priority is config-driven via the services.yaml tag.
     * The in-code getPriority() override is redundant for a zero-priority handler
     * and has been removed; EventListenerProvider falls back to 0 automatically.
     */
    public function testDoesNotOverridePriorityMethod(): void
    {
        $handler = $this->createHandler();

        $this->assertFalse(
            method_exists($handler, 'getPriority'),
            'getPriority() must not be declared — priority is owned by the services.yaml tag'
        );
    }

    private function createContextWithContract(PaymentContractInterface $contract): EventContext
    {
        $context = new EventContext([
            'shopId' => 1,
            'userId' => 'user_123',
        ]);
        $context->setContract($contract);

        return $context;
    }
}
