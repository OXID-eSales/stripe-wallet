<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Webhook;

use OxidEsales\PaymentBase\Repository\WebhookLogRepositoryInterface;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\PaymentBase\Webhook\AbstractWebhookProcessor;
use OxidEsales\PaymentBase\Webhook\Exception\WebhookSignatureException;
use OxidEsales\PaymentBase\Webhook\WebhookEvent;
use OxidEsales\PaymentBase\Webhook\WebhookRequest;
use OxidEsales\PaymentBase\Webhook\WebhookResult;
use OxidEsales\Payments\Stripe\Core\StripeDefinitions;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use Psr\Log\LoggerInterface;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

/**
 * Stripe webhook processor.
 *
 * Extends AbstractWebhookProcessor to handle Stripe-specific webhook processing:
 * - Signature verification using Stripe SDK
 * - Event routing to the registered StripeWebhookEventHandlerInterface handlers
 * - Support for payment_intent, charge, and checkout.session events
 *
 * Event routing is open-for-extension (R-2.2 OCP): new event types are handled by
 * registering a new StripeWebhookEventHandlerInterface tagged 'stripe.webhook_handler'
 * in services.yaml, without editing this class.
 *
 * @since Sprint 5
 * @since Sprint 114.4 — match dispatch replaced by tagged handler registry (OCP)
 */
class StripeWebhookProcessor extends AbstractWebhookProcessor
{
    private ?string $lastContractId = null;
    private ?string $judgedEventId = null;
    private ?string $judgedRefusal = null;

    /**
     * @param iterable<StripeWebhookEventHandlerInterface> $handlers Tagged stripe.webhook_handler services
     */
    public function __construct(
        WebhookLogRepositoryInterface $logRepository,
        LoggerInterface $logger,
        private readonly ModuleConfigurationServiceInterface $config,
        private readonly WebhookOriginPolicyInterface $origin,
        private readonly iterable $handlers,
        ThrowableSummaryInterface $throwableSummary
    ) {
        parent::__construct($logRepository, $logger, $throwableSummary);
    }

    protected function getProviderName(): string
    {
        return StripeDefinitions::PROVIDER;
    }

    /**
     * @throws WebhookSignatureException
     */
    protected function parseAndValidateRequest(WebhookRequest $request): WebhookEvent
    {
        try {
            $stripeEvent = Webhook::constructEvent(
                $request->payload,
                $request->signature,
                $this->config->getWebhookSecret()
            );

            /** @var array<string, mixed> $eventData */
            $eventData = $stripeEvent->data->toArray();
            $account = $stripeEvent->toArray()['account'] ?? null;

            return new WebhookEvent(
                id: $stripeEvent->id,
                type: $stripeEvent->type,
                data: StripeEventEnvelope::into($eventData, is_string($account) ? $account : null, (bool) $stripeEvent->livemode),
                created: $stripeEvent->created
            );
        } catch (SignatureVerificationException $e) {
            throw new WebhookSignatureException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * STRP-187: Stripe delivers an event to every endpoint of the account - subshops sharing one account, the
     * platform's Connect endpoint of every shop. payment-base claims the event id across all shops, so the shop that
     * does not own the event answers before the claim; claiming it would leave the owner "Already processed".
     */
    protected function refusalBeforeClaim(WebhookEvent $event): ?WebhookResult
    {
        return $this->refusalOf($event);
    }

    protected function processEvent(WebhookEvent $event): WebhookResult
    {
        $this->lastContractId = null;

        // Judged before the claim already (the verdict is kept); a payment-base without that step judges here.
        $refusal = $this->refusalOf($event);
        if ($refusal !== null) {
            return $refusal;
        }

        foreach ($this->handlers as $handler) {
            if (!$handler->supports($event->type)) {
                continue;
            }

            $outcome = $handler->handle($event);
            $this->lastContractId = $outcome->contractId;
            return $outcome->result;
        }

        return WebhookResult::skipped("Unhandled event type: {$event->type}");
    }

    /**
     * Why the event is not this shop's, as the 200 answer Stripe must not retry; null when it is the shop's. One
     * verdict per event: the origin policy may look the contract up.
     */
    private function refusalOf(WebhookEvent $event): ?WebhookResult
    {
        if ($this->judgedEventId !== $event->id) {
            $this->judgedEventId = $event->id;
            $this->judgedRefusal = $this->origin->refusalFor($event);
            if ($this->judgedRefusal !== null) {
                $this->logger->warning('Stripe event is not this shop\'s: ignored', [
                    'eventId' => $event->id,
                    'eventType' => $event->type,
                    'reason' => $this->judgedRefusal,
                ]);
            }
        }

        return $this->judgedRefusal === null ? null : WebhookResult::success($this->judgedRefusal);
    }

    /**
     * The contract the delivery processed last touched; the webhook file log carries it (VR-18 L4).
     */
    public function lastContractId(): ?string
    {
        return $this->lastContractId;
    }

    protected function getContractIdFromResult(WebhookResult $result): ?string
    {
        return $this->lastContractId;
    }
}
