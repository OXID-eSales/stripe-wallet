<?php

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\EventSystem\Handler;

use OxidEsales\Payments\Stripe\Core\ShopParameter;
use OxidEsales\Payments\Stripe\Core\ShopId;
use OxidEsales\PaymentBase\Adapter\ShopAdapterInterface;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\EventSystem\Event\EventContext;
use OxidEsales\PaymentBase\EventSystem\Handler\HandlerInterface;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\Service\FileLoggerInterface;
use OxidEsales\PaymentBase\Service\IframeCheckoutSettingsInterface;
use OxidEsales\PaymentBase\Checkout\Return\ContractReturnTokenServiceInterface;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;
use OxidEsales\Payments\Stripe\Service\CheckoutSessionServiceInterface;
use OxidEsales\Payments\Stripe\Service\StripeCheckoutCustomerResolverInterface;
use OxidEsales\Payments\Stripe\EventSystem\Event\StripeCheckoutSessionRequestEvent;
use RuntimeException;

/**
 * Creates Stripe Checkout Session for contract-first payment flow.
 *
 * Key differences from Bartek's OrderController::createCheckoutSession():
 * - Uses CONTRACT ID in metadata instead of order ID
 * - No order is created at this point
 * - Line items are built from contract's basket snapshot
 *
 * Flow:
 * 1. StripeCheckoutSessionRequestEvent dispatched by controller
 * 2. ContractCreationHandler creates contract (runs first via priority)
 * 3. This handler creates Stripe Checkout Session with contract_id
 * 4. Session ID returned to controller for redirect
 */
class StripeCheckoutSessionHandler implements HandlerInterface
{
    public function __construct(
        private readonly CheckoutSessionServiceInterface $checkoutSessionService,
        private readonly ContractRepositoryInterface $contractRepository,
        private readonly ContractReturnTokenServiceInterface $returnTokens,
        private readonly ShopAdapterInterface $shopAdapter,
        // STRP-189: the one customer rule shared with the OPC / headless path (StripePaymentHandler).
        private readonly StripeCheckoutCustomerResolverInterface $customerResolver,
        private readonly FileLoggerInterface $eventLogger,
        private readonly IframeCheckoutSettingsInterface $iframeSettings
    ) {
    }

    public static function getHandledEventClass(): string
    {
        return StripeCheckoutSessionRequestEvent::class;
    }

    public function handle(object $event): void
    {
        $this->logEvent('StripeCheckoutSessionHandler::handle() START');

        if (!$event instanceof StripeCheckoutSessionRequestEvent) {
            $this->logEvent('StripeCheckoutSessionHandler: Wrong event type, skipping');
            return;
        }

        $context = $event->getContext();
        $contract = $context->getContract();

        if ($contract === null) {
            $this->logEvent('StripeCheckoutSessionHandler: ERROR - Contract not found in context');
            throw new RuntimeException('Contract not found in context. ContractCreationHandler must run first.');
        }

        $this->logEvent('StripeCheckoutSessionHandler: Contract found', [
            'contractId' => $contract->getId(),
        ]);

        // Build checkout parameters and resolve customer
        $params = $this->buildCheckoutParams($context, $contract);
        $customer = $this->customerResolver->resolve(
            $context->getUser(),
            $this->getContextString($context, 'userId', '')
        );
        $stripeCustomerId = $customer['customerId'];

        $this->logEvent('StripeCheckoutSessionHandler: Creating checkout session', [
            'contractId' => $params['contractId'],
            'captureMode' => $params['captureMode'],
            'orderId' => $params['orderId'],
            'orderNumber' => $params['orderNumber'],
            'stripeCustomerId' => $stripeCustomerId,
            'savedCards' => $customer['savedCards'],
        ]);

        $embedded = $this->iframeSettings->isEnabled();

        $result = $this->checkoutSessionService->createSession(
            $params['contractId'],
            $contract->getBasketSnapshot(),
            $params['successUrl'],
            $params['cancelUrl'],
            $params['shopId'],
            $params['captureMode'],
            $params['orderId'],
            $params['orderNumber'],
            $stripeCustomerId,
            $embedded,
            $customer['savedCards'],
            $customer['email']
        );

        if (!$result->isSuccessful()) {
            $this->logEvent('StripeCheckoutSessionHandler: ERROR - Session creation failed', [
                'error' => $result->getErrorMessage(),
            ]);
            throw new RuntimeException(
                'Failed to create checkout session: ' . ($result->getErrorMessage() ?? 'Unknown error')
            );
        }

        $this->logEvent('StripeCheckoutSessionHandler: Session created', [
            'sessionId' => $result->getSessionId(),
        ]);

        // Store session ID in contract via setProvider
        $contract->setProvider(StripeDefinitions::PROVIDER, $result->getSessionId() ?? '', $params['successUrl']);

        $this->contractRepository->save($contract);

        // Update context for controller
        $context->set('checkoutSessionId', $result->getSessionId());
        $context->set('checkoutUrl', $result->getCheckoutUrl());
        $context->set('clientSecret', $result->getClientSecret());
        $context->set('renderMode', $embedded ? 'iframe' : 'redirect');

        $this->logEvent('StripeCheckoutSessionHandler::handle() END', [
            'checkoutSessionId' => $result->getSessionId(),
        ]);
    }

    /**
     * Build all parameters needed for checkout session creation.
     *
     * @return array{contractId: string, captureMode: string, shopId: string, successUrl: string, cancelUrl: string, orderId: ?string, orderNumber: ?string}
     */
    private function buildCheckoutParams(EventContext $context, PaymentContractInterface $contract): array
    {
        $contractId = $contract->getId() ?? '';
        $captureMode = $this->getContextString($context, 'captureMode', StripeDefinitions::CAPTURE_MODE_AUTOMATIC);
        $shopUrl = $this->getContextString($context, 'shopUrl', $this->shopAdapter->getShopUrl());
        $sessionId = $this->getContextString($context, 'sessionId', '');

        $rawLangId = $context->get('languageId');
        $languageId = is_numeric($rawLangId) ? (int) $rawLangId : 0;
        // Sprint 133 (F14): no silent fallback to shop 1 on EE multishop. Sprint 148 (AW): the controller
        // sends the shop id as an integer and the OPC path as a string; a string-only read took '1' for
        // the integer of a subshop, so the return URLs and the Stripe metadata named shop 1.
        $shopIdInt = $this->shopIdOf($context);

        // VR-20 R5: payment-base's shared return token, bound to the shopper and expiring.
        $contractToken = $this->returnTokens->generateToken($contractId, $contract->getUserId());
        $successUrl = $this->checkoutSessionService->buildSuccessUrl($shopUrl, $contractId, $contractToken, $sessionId, $languageId, $shopIdInt);
        $cancelUrl = $shopUrl . 'index.php?cl=order&fnc=checkoutCancel&lang=' . $languageId . ShopParameter::always($shopIdInt);

        $orderId = $contract->getOrderId();
        $orderNumber = $contract->getMetadata('order_number');
        $orderNumberString = is_scalar($orderNumber) ? (string) $orderNumber : null;

        return [
            'contractId' => $contractId,
            'captureMode' => $captureMode,
            'shopId' => (string) $shopIdInt,
            'successUrl' => $successUrl,
            'cancelUrl' => $cancelUrl,
            'orderId' => $orderId,
            'orderNumber' => $orderNumberString,
        ];
    }

    /**
     * @throws RuntimeException when the context names no shop
     */
    private function shopIdOf(EventContext $context): int
    {
        $shopId = $context->get('shopId');

        return ShopId::of(is_int($shopId) || is_string($shopId) ? $shopId : null, 'checkout session handler');
    }

    /**
     * Get a typed string value from EventContext.
     */
    private function getContextString(EventContext $context, string $key, string $default): string
    {
        $value = $context->get($key, $default);

        return is_string($value) ? $value : $default;
    }

    /**
     * Log event to file logger for debugging.
     *
     * @param string $message
     * @param array<string, mixed> $context
     */
    private function logEvent(string $message, array $context = []): void
    {
        $this->eventLogger->log($message, $context);
    }
}
