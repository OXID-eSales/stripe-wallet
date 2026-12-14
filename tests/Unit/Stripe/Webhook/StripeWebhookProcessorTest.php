<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Tests\Unit\Stripe\Webhook;

use DateTimeImmutable;
use OxidEsales\PaymentBase\Repository\WebhookLogRepositoryInterface;
use OxidEsales\PaymentBase\Webhook\Exception\WebhookSignatureException;
use OxidEsales\PaymentBase\Webhook\WebhookEvent;
use OxidEsales\PaymentBase\Webhook\WebhookRequest;
use OxidEsales\PaymentBase\Webhook\WebhookResult;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Webhook\StripeEventEnvelope;
use OxidEsales\Payments\Stripe\Webhook\StripeWebhookEventHandlerInterface;
use OxidEsales\Payments\Stripe\Webhook\WebhookOriginPolicyInterface;
use OxidEsales\Payments\Stripe\Webhook\StripeWebhookOutcome;
use OxidEsales\PaymentBase\Logging\ThrowableSummary;
use OxidEsales\Payments\Stripe\Webhook\StripeWebhookProcessor;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for StripeWebhookProcessor infrastructure (non-routing concerns).
 *
 * Event-type routing behavior is covered exhaustively by
 * StripeWebhookProcessorCharacterizationTest.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\OxidEsales\Payments\Stripe\Webhook\StripeWebhookProcessor::class)]
class StripeWebhookProcessorTest extends TestCase
{
    private WebhookLogRepositoryInterface&MockObject $logRepository;
    private LoggerInterface&MockObject $logger;
    private ModuleConfigurationServiceInterface&MockObject $config;

    protected function setUp(): void
    {
        $this->logRepository = $this->createMock(WebhookLogRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->config = $this->createMock(ModuleConfigurationServiceInterface::class);
    }

    public function testGetProviderNameReturnsStripe(): void
    {
        $processor = $this->createProcessor();

        $reflection = new \ReflectionClass($processor);
        $method = $reflection->getMethod('getProviderName');

        $this->assertSame('stripe', $method->invoke($processor));
    }

    public function testParseAndValidateRequestThrowsOnInvalidSignature(): void
    {
        $this->config->expects($this->once())
            ->method('getWebhookSecret')
            ->willReturn('whsec_test_secret');

        $request = new WebhookRequest(
            payload: '{"id":"evt_123"}',
            signature: 'invalid_signature',
            remoteIp: '127.0.0.1',
            receivedAt: new DateTimeImmutable()
        );

        $processor = $this->createProcessor();

        $reflection = new \ReflectionClass($processor);
        $method = $reflection->getMethod('parseAndValidateRequest');

        $this->expectException(WebhookSignatureException::class);
        $method->invoke($processor, $request);
    }

    public function testProcessEventDispatchesToSupportingHandler(): void
    {
        $event = new WebhookEvent(
            id: 'evt_dispatch',
            type: 'charge.refunded',
            data: ['object' => ['id' => 'ch_x']],
            created: time()
        );

        $expectedResult = WebhookResult::success('charge_refunded');

        $handler = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $handler->method('supports')->with('charge.refunded')->willReturn(true);
        $handler->expects($this->once())
            ->method('handle')
            ->with($event)
            ->willReturn(StripeWebhookOutcome::of($expectedResult, 'ctr-dispatch'));

        $processor = $this->createProcessor([$handler]);

        $result = $this->invokeProtected($processor, 'processEvent', $event);

        $this->assertSame('charge_refunded', $result->action);
        $this->assertSame(
            'ctr-dispatch',
            $this->invokeProtected($processor, 'getContractIdFromResult', $result)
        );
    }

    public function testProcessEventSkipsNonSupportingHandlerAndDispatchesToSupporting(): void
    {
        $event = new WebhookEvent(
            id: 'evt_order',
            type: 'payment_intent.succeeded',
            data: ['object' => ['id' => 'pi_x']],
            created: time()
        );

        $nonSupporting = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $nonSupporting->method('supports')->willReturn(false);
        $nonSupporting->expects($this->never())->method('handle');

        $supporting = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $supporting->method('supports')->with('payment_intent.succeeded')->willReturn(true);
        $supporting->expects($this->once())
            ->method('handle')
            ->willReturn(StripeWebhookOutcome::of(WebhookResult::success('contract_fulfilled'), 'ctr-1'));

        $processor = $this->createProcessor([$nonSupporting, $supporting]);

        $result = $this->invokeProtected($processor, 'processEvent', $event);

        $this->assertSame('contract_fulfilled', $result->action);
    }

    public function testProcessEventReturnsSkippedWhenNoHandlerSupports(): void
    {
        $event = new WebhookEvent(
            id: 'evt_unknown',
            type: 'customer.created',
            data: ['object' => ['id' => 'cus_x']],
            created: time()
        );

        $processor = $this->createProcessor();

        $result = $this->invokeProtected($processor, 'processEvent', $event);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('skipped', $result->action);
        $this->assertSame('Unhandled event type: customer.created', $result->error);
    }

    public function testProcessEventPropagatesContractIdFromOutcome(): void
    {
        $event = new WebhookEvent(
            id: 'evt_cid',
            type: 'charge.dispute.created',
            data: ['object' => ['id' => 'dp_1']],
            created: time()
        );

        $handler = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $handler->method('supports')->willReturn(true);
        $handler->method('handle')->willReturn(
            StripeWebhookOutcome::of(WebhookResult::success('dispute_logged'), 'ctr-linked')
        );

        $processor = $this->createProcessor([$handler]);

        $result = $this->invokeProtected($processor, 'processEvent', $event);

        $this->assertSame(
            'ctr-linked',
            $this->invokeProtected($processor, 'getContractIdFromResult', $result)
        );
    }

    public function testProcessEventSetsNullContractIdWhenHandlerReturnsNullContractId(): void
    {
        $event = new WebhookEvent(
            id: 'evt_nocontract',
            type: 'charge.dispute.created',
            data: ['object' => ['id' => 'dp_2']],
            created: time()
        );

        $handler = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $handler->method('supports')->willReturn(true);
        $handler->method('handle')->willReturn(
            StripeWebhookOutcome::of(WebhookResult::success('dispute_logged'))
        );

        $processor = $this->createProcessor([$handler]);

        $result = $this->invokeProtected($processor, 'processEvent', $event);

        $this->assertNull($this->invokeProtected($processor, 'getContractIdFromResult', $result));
    }

    public function testProcessEventFallsThroughForChargeCaptured(): void
    {
        // charge.captured is not handled — it was dead code removed in Sprint 112.
        $event = new WebhookEvent(
            id: 'evt_123',
            type: 'charge.captured',
            data: ['object' => ['id' => 'ch_x', 'payment_intent' => 'pi_x']],
            created: time()
        );

        $processor = $this->createProcessor();

        $result = $this->invokeProtected($processor, 'processEvent', $event);

        $this->assertSame('skipped', $result->action);
        $this->assertSame('Unhandled event type: charge.captured', $result->error);
    }

    /**
     * VR-23 T3 (S-2): an event of another merchant's account never reaches a handler, and is answered 200 so
     * Stripe does not retry it for days.
     */
    public function testAnEventTheOriginPolicyRefusesIsAnsweredSuccessfullyAndReachesNoHandler(): void
    {
        $handler = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $handler->expects($this->never())->method('handle');
        $origin = $this->createMock(WebhookOriginPolicyInterface::class);
        $event = new WebhookEvent('evt_foreign', 'payment_intent.canceled', StripeEventEnvelope::into(['object' => ['id' => 'pi_x']], 'acct_other', true), time());
        $origin->method('refusalFor')->with($event)->willReturn('ignored_foreign_account');

        $result = $this->invokeProtected($this->createProcessor([$handler], $origin), 'processEvent', $event);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('ignored_foreign_account', $result->action);
    }

    public function testAnEventTheOriginPolicyAcceptsIsHandled(): void
    {
        $event = new WebhookEvent('evt_own', 'charge.refunded', StripeEventEnvelope::into(['object' => ['id' => 'ch_x']], null, true), time());
        $handler = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $handler->method('supports')->willReturn(true);
        $handler->expects($this->once())->method('handle')->willReturn(StripeWebhookOutcome::of(WebhookResult::success('charge_refunded')));
        $origin = $this->createMock(WebhookOriginPolicyInterface::class);
        $origin->method('refusalFor')->willReturn(null);

        $result = $this->invokeProtected($this->createProcessor([$handler], $origin), 'processEvent', $event);

        $this->assertSame('charge_refunded', $result->action);
    }

    /**
     * STRP-187: the refusal comes before payment-base claims the event id, which is shared by all shops; the shop
     * that owns the event must still be able to claim it.
     */
    public function testAnEventTheOriginPolicyRefusesIsAnsweredBeforeItIsClaimed(): void
    {
        $event = new WebhookEvent('evt_other_shop', 'payment_intent.succeeded', ['object' => ['id' => 'pi_x']], time());
        $origin = $this->createMock(WebhookOriginPolicyInterface::class);
        $origin->method('refusalFor')->willReturn('ignored_foreign_shop');

        $result = $this->invokeProtected($this->createProcessor([], $origin), 'refusalBeforeClaim', $event);

        $this->assertInstanceOf(WebhookResult::class, $result);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('ignored_foreign_shop', $result->action);
    }

    public function testAnEventIsJudgedOnceThoughItIsAskedBeforeTheClaimAndAgainWhenProcessed(): void
    {
        $event = new WebhookEvent('evt_own', 'charge.refunded', ['object' => ['id' => 'ch_x']], time());
        $handler = $this->createMock(StripeWebhookEventHandlerInterface::class);
        $handler->method('supports')->willReturn(true);
        $handler->expects($this->once())->method('handle')->willReturn(StripeWebhookOutcome::of(WebhookResult::success('charge_refunded')));
        $origin = $this->createMock(WebhookOriginPolicyInterface::class);
        $origin->expects($this->once())->method('refusalFor')->willReturn(null);
        $processor = $this->createProcessor([$handler], $origin);

        $this->assertNull($this->invokeProtected($processor, 'refusalBeforeClaim', $event));
        $this->assertSame('charge_refunded', $this->invokeProtected($processor, 'processEvent', $event)->action);
    }

    /**
     * What parseAndValidateRequest builds carries the envelope the policy judges: the Stripe account the event
     * belongs to (Connect) and whether it is a live-mode event.
     */
    public function testAVerifiedEventCarriesItsAccountAndMode(): void
    {
        $secret = 'whsec_test_secret';
        $this->config->method('getWebhookSecret')->willReturn($secret);
        $payload = (string) json_encode([
            'id' => 'evt_1', 'object' => 'event', 'type' => 'charge.refunded', 'created' => time(),
            'livemode' => false, 'account' => 'acct_other',
            'data' => ['object' => ['id' => 'ch_1']],
        ]);
        $timestamp = time();
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

        $event = $this->invokeProtected(
            $this->createProcessor(),
            'parseAndValidateRequest',
            new WebhookRequest($payload, $signature, '127.0.0.1', new DateTimeImmutable())
        );

        $envelope = StripeEventEnvelope::from($event);
        $this->assertNotNull($envelope);
        $this->assertSame('acct_other', $envelope->account);
        $this->assertFalse($envelope->livemode);
        $this->assertSame('ch_1', $event->getObjectId());
    }

    /**
     * @param list<StripeWebhookEventHandlerInterface> $handlers
     */
    private function createProcessor(array $handlers = [], ?WebhookOriginPolicyInterface $origin = null): StripeWebhookProcessor
    {
        $accepting = $this->createMock(WebhookOriginPolicyInterface::class);
        $accepting->method('refusalFor')->willReturn(null);

        return new StripeWebhookProcessor(
            $this->logRepository,
            $this->logger,
            $this->config,
            $origin ?? $accepting,
            $handlers,
            new ThrowableSummary([])
        );
    }

    private function invokeProtected(StripeWebhookProcessor $processor, string $method, mixed ...$args): mixed
    {
        $reflection = new \ReflectionClass($processor);
        return $reflection->getMethod($method)->invoke($processor, ...$args);
    }
}
