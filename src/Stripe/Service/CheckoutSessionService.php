<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

use OxidEsales\Payments\Stripe\Core\ShopParameter;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\PaymentBase\Adapter\Exception\PaymentAdapterException;
use OxidEsales\PaymentBase\Contract\BasketSnapshot;
use OxidEsales\PaymentBase\Contract\ReplacedAttempts;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\EventSystem\EventDispatcherInterface;
use OxidEsales\Payments\Stripe\EventSystem\Event\StripeCancelUrlBuildEvent;
use OxidEsales\Payments\Stripe\EventSystem\Event\StripeSuccessUrlBuildEvent;
use OxidEsales\Payments\Stripe\Core\AmountConverter;
use OxidEsales\Payments\Stripe\Core\CheckoutEmailFingerprint;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;
use OxidEsales\Payments\Stripe\Service\Result\CheckoutSessionResult;
use OxidEsales\Payments\Stripe\Service\Factory\StripeAdapterFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for creating Stripe checkout sessions.
 *
 * SOLID Principles:
 * - SRP: Handles checkout session creation only
 * - OCP: Can be extended for different checkout configurations
 * - DIP: Depends on abstractions (interfaces)
 * - ISP: Focused interface for checkout session operations only
 *
 * @since 2.0.0
 */
class CheckoutSessionService implements CheckoutSessionServiceInterface
{
    public function __construct(
        private readonly StripeAdapterFactoryInterface $adapterFactory,
        // OPC-175: each session is stamped with the attempt of its contract.
        private readonly ContractRepositoryInterface $contracts,
        private readonly ThrowableSummaryInterface $throwableSummary,
        private readonly LoggerInterface $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LanguageResolverInterface $languageResolver,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function createSession(
        string $contractId,
        BasketSnapshot $basketSnapshot,
        string $successUrl,
        string $cancelUrl,
        string $shopId = '1',
        string $captureMode = StripeDefinitions::CAPTURE_MODE_AUTOMATIC,
        ?string $orderId = null,
        ?string $orderNumber = null,
        ?string $stripeCustomerId = null,
        bool $embedded = false,
        bool $savedCards = false,
        ?string $customerEmail = null
    ): CheckoutSessionResult {
        $attempt = $this->attemptOf($contractId);

        try {
            $lineItems = $this->buildLineItems($basketSnapshot);

            // OPC-175: the attempt tells a late event of a replaced session from
            // one of the attempt the contract continues with.
            $sessionMetadata = [
                'contract_id' => $contractId,
                'contract_attempt' => $attempt,
                'shop_id' => $shopId,
            ];

            $paymentIntentMetadata = [
                'contract_id' => $contractId,
                'contract_attempt' => $attempt,
            ];

            // STRP-75: Include order info in metadata when available
            if ($orderId !== null) {
                $sessionMetadata['order_id'] = $orderId;
                $paymentIntentMetadata['order_id'] = $orderId;
            }

            if ($this->isKnown($orderNumber)) {
                $sessionMetadata['order_number'] = $orderNumber;
                $paymentIntentMetadata['order_number'] = $orderNumber;
            }

            $params = [
                'mode' => 'payment',
                'line_items' => $lineItems,
                'metadata' => $sessionMetadata,
                'payment_intent_data' => [
                    'capture_method' => $captureMode,
                    'metadata' => $paymentIntentMetadata,
                ],
            ];

            // STRP-179: surface the OXID order number in the PaymentIntent description —
            // the field the merchant scans in the Stripe admin's Payments list (the old
            // Stripe module did this). Metadata alone is not shown there. Omitted when the
            // order number is not yet known, rather than labelling a payment "Order ".
            if ($this->isKnown($orderNumber)) {
                $params['payment_intent_data']['description'] = 'Order ' . $orderNumber;
            }

            // Stripe renders in the session's locale; without one it follows the BROWSER's language.
            $params['locale'] = StripeLocale::forLanguage($this->languageResolver->getActiveLanguageAbbreviation());

            // Stripe Embedded Checkout renders inline in an iframe (ui_mode=embedded).
            // ui_mode/return_url and success_url/cancel_url are mutually exclusive.
            if ($embedded) {
                $params['ui_mode'] = 'embedded';
                $params['return_url'] = $successUrl;
            } else {
                $params['success_url'] = $successUrl;
                $params['cancel_url'] = $cancelUrl;
            }

            $params = $this->withCustomer($params, $stripeCustomerId, $savedCards, $customerEmail);

            $session = $this->adapterFactory->getStripeAdapter()->createCheckoutSession($params);

            $this->logger->info('Checkout session created', [
                'session_id' => $session->id,
                'contract_id' => $contractId,
                'order_number' => $orderNumber,
            ]);

            if ($embedded) {
                return CheckoutSessionResult::embedded($session->id, (string) $session->clientSecret);
            }

            return CheckoutSessionResult::success($session->id, $session->url);
        } catch (PaymentAdapterException $e) {
            $this->logger->error('Failed to create checkout session', [
                'contract_id' => $contractId,
                'throwable' => $this->throwableSummary->fromThrowable($e),
                'code' => $e->getCode(),
            ]);

            return CheckoutSessionResult::failure($e->getMessage(), $e->getErrorCode());
        }
    }

    /**
     * @inheritDoc
     *
     * Builds Stripe-formatted line items from basket snapshot.
     *
     * When discounts or vouchers are present in the snapshot, uses totalGross
     * (the authoritative basket total from OXID) as a single line item.
     * Stripe doesn't support negative line item amounts, so itemized display
     * is only possible when no discounts are applied.
     *
     * When no discounts are present, items are sent individually for better
     * visibility on the Stripe Checkout page.
     */
    /**
     * @return array<int, array<string, mixed>> Stripe-formatted line items
     */
    public function buildLineItems(BasketSnapshot $snapshot): array
    {
        $currency = strtolower($snapshot->getCurrency());

        if (!empty($snapshot->getDiscounts())) {
            return $this->buildTotalLineItem($snapshot, $currency);
        }

        $itemized = $this->buildItemizedLineItems($snapshot, $currency);

        if ($this->itemizedTotalCents($snapshot, $currency) === $this->totalGrossCents($snapshot, $currency)) {
            return $itemized;
        }

        // Per-line gross prices rounded to cents can sum to a different total
        // than OXID's grouped-VAT basket total (STRP-157 rounding residue).
        // Stripe must charge the authoritative cart total, so fall back to a
        // single total line item instead of under/over-charging by a cent.
        return $this->buildTotalLineItem($snapshot, $currency);
    }

    /**
     * Build individual line items from snapshot items (products, shipping, fees).
     *
     * Used when no discounts are applied, so item sum matches totalGross.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildItemizedLineItems(BasketSnapshot $snapshot, string $currency): array
    {
        $lineItems = [];

        foreach ($snapshot->getItems() as $item) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => AmountConverter::toMinorUnits($this->itemUnitPrice($item), $currency),
                    'product_data' => [
                        'name' => $this->itemTitle($item),
                    ],
                ],
                'quantity' => $this->itemQuantity($item),
            ];
        }

        return $lineItems;
    }

    /**
     * Sum of the itemized line items in minor units (cents).
     */
    private function itemizedTotalCents(BasketSnapshot $snapshot, string $currency): int
    {
        $sumCents = 0;

        foreach ($snapshot->getItems() as $item) {
            $sumCents += AmountConverter::toMinorUnits($this->itemUnitPrice($item), $currency)
                * $this->itemQuantity($item);
        }

        return $sumCents;
    }

    /**
     * Authoritative OXID basket gross total in minor units (cents).
     */
    private function totalGrossCents(BasketSnapshot $snapshot, string $currency): int
    {
        return AmountConverter::toMinorUnits($snapshot->getTotalGross(), $currency);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function itemTitle(array $item): string
    {
        return isset($item['title']) && is_string($item['title']) ? $item['title'] : 'Product';
    }

    /**
     * @param array<string, mixed> $item
     */
    private function itemUnitPrice(array $item): float
    {
        return isset($item['unitPrice']) && (is_float($item['unitPrice']) || is_int($item['unitPrice']))
            ? (float) $item['unitPrice']
            : 0.0;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function itemQuantity(array $item): int
    {
        return isset($item['quantity']) && is_int($item['quantity']) ? $item['quantity'] : 1;
    }

    /**
     * Build a single line item using totalGross from the basket snapshot.
     *
     * Used when discounts/vouchers are present. Stripe doesn't support negative
     * line item amounts, so we use the authoritative totalGross from OXID's
     * basket engine which already includes all discounts, shipping, and fees.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildTotalLineItem(BasketSnapshot $snapshot, string $currency): array
    {
        $totalCents = AmountConverter::toMinorUnits($snapshot->getTotalGross(), $currency);

        return [
            [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $totalCents,
                    'product_data' => [
                        'name' => 'Order Total',
                    ],
                ],
                'quantity' => 1,
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function buildSuccessUrl(
        string $shopUrl,
        string $contractId,
        string $contractToken,
        string $sessionId = '',
        int $languageId = 0,
        int $shopId = 1
    ): string {
        $url = $shopUrl . 'index.php?cl=order&fnc=checkoutSuccess'
            . '&lang=' . $languageId
            . ShopParameter::always($shopId)
            . '&session_id={CHECKOUT_SESSION_ID}'
            . '&contract_id=' . urlencode($contractId)
            . '&contract_token=' . urlencode($contractToken);

        // Include OXID session ID to preserve session across external redirect
        if ($sessionId !== '') {
            $url .= '&force_sid=' . urlencode($sessionId);
        }

        $event = new StripeSuccessUrlBuildEvent($url, $contractId);
        $this->eventDispatcher->dispatch($event);
        $url = $event->getUrl();

        return $url;
    }

    /**
     * @inheritDoc
     */
    public function buildCancelUrl(string $cancelUrl): string
    {
        $event = new StripeCancelUrlBuildEvent($cancelUrl);
        $this->eventDispatcher->dispatch($event);
        $cancelUrl = $event->getUrl();

        return $cancelUrl;
    }

    /**
     * The number of provider attempts the contract has replaced so far.
     */
    /**
     * An order number that is not known yet arrives as null or as an empty text; neither is a label.
     */
    private function isKnown(?string $orderNumber): bool
    {
        return $orderNumber !== null && $orderNumber !== '';
    }

    /**
     * Sprint 45: the customer prefills the e-mail. stripe-saved-cards (STRP-188): with saved cards the customer can
     * save and remove cards; Checkout shows only cards Stripe may redisplay (default: `always`). STRP-188 / STRP-190:
     * without a customer (a guest) the shop e-mail is prefilled as `customer_email` - Stripe takes one or the other.
     * The session remembers the e-mail it was made for, so a changed e-mail is never handed an old session.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCustomer(array $params, ?string $customerId, bool $savedCards, ?string $email): array
    {
        if ($email !== null && trim($email) !== '') {
            $params['metadata'][CheckoutEmailFingerprint::METADATA_KEY] = CheckoutEmailFingerprint::of($email);
        }
        if ($customerId === null) {
            if ($email !== null && trim($email) !== '') {
                $params['customer_email'] = trim($email);
            }

            return $params;
        }

        $params['customer'] = $customerId;
        if ($savedCards) {
            $params['saved_payment_method_options'] = [
                'payment_method_save' => 'enabled',
                'payment_method_remove' => 'enabled',
            ];
        }

        return $params;
    }

    private function attemptOf(string $contractId): string
    {
        $contract = $this->contracts->findById($contractId);
        if ($contract === null) {
            throw new \RuntimeException('No contract ' . $contractId . ' for the Stripe checkout session');
        }

        return (string) count(ReplacedAttempts::of($contract));
    }
}
