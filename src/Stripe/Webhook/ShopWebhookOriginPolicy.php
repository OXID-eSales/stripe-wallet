<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Webhook;

use OxidEsales\PaymentBase\Adapter\ShopAdapterInterface;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\Repository\ContractRepositoryInterface;
use OxidEsales\PaymentBase\Webhook\WebhookEvent;
use OxidEsales\Payments\Stripe\Service\ModuleConfigurationServiceInterface;
use OxidEsales\Payments\Stripe\Service\ShopStripeAccountInterface;

/**
 * VR-23 T3 (S-2): the platform's Connect endpoint receives the events of every connected account, live and test. Only
 * an event of the shop's own mode, and - when it names an account - of the shop's own account, is the shop's. Anything
 * else is answered successfully (Stripe must not retry it) and touches nothing: a connected merchant can put this
 * shop's contract id into the metadata of its own PaymentIntent.
 *
 * STRP-187: subshops of one EE installation can share a Stripe account (and every shop's platform endpoint receives
 * every connected account's events), so Stripe delivers one event to the endpoint of each shop. The event is the shop's
 * only when the contract it concerns was made in this shop - or, without a contract, when the shop id the module put
 * into the metadata is this shop's. An event that names neither is judged by mode and account only, as before.
 */
final class ShopWebhookOriginPolicy implements WebhookOriginPolicyInterface
{
    public const FOREIGN_ACCOUNT = 'ignored_foreign_account';
    public const LIVEMODE_MISMATCH = 'ignored_livemode_mismatch';
    public const FOREIGN_SHOP = 'ignored_foreign_shop';

    public function __construct(
        private readonly ModuleConfigurationServiceInterface $config,
        private readonly ShopStripeAccountInterface $shopAccount,
        private readonly ContractRepositoryInterface $contracts,
        private readonly ShopAdapterInterface $shop,
        private readonly StripeWebhookEventParser $parser
    ) {
    }

    public function refusalFor(WebhookEvent $event): ?string
    {
        $envelope = StripeEventEnvelope::from($event);
        if ($envelope === null) {
            return null;
        }
        if ($envelope->livemode === $this->config->isTestMode()) {
            return self::LIVEMODE_MISMATCH;
        }
        if ($envelope->account !== null && $envelope->account !== $this->shopAccount->id()) {
            return self::FOREIGN_ACCOUNT;
        }
        $owner = $this->shopOf($event);
        if ($owner !== null && $owner !== (int) $this->shop->getShopId()) {
            return self::FOREIGN_SHOP;
        }

        return null;
    }

    /**
     * The shop the event belongs to: the contract's (the shop it was made in), else the metadata's `shop_id`; null
     * when the event names neither.
     */
    private function shopOf(WebhookEvent $event): ?int
    {
        $contract = $this->contractOf($event);
        if ($contract !== null) {
            return $contract->getShopId();
        }

        $metadata = $event->getObject()['metadata'] ?? null;
        $shopId = is_array($metadata) ? ($metadata['shop_id'] ?? null) : null;

        return is_numeric($shopId) ? (int) $shopId : null;
    }

    /**
     * The contract the event concerns: named by the metadata (`contract_id`), or indexed by the object's id (a
     * PaymentIntent, a Checkout Session) or by the PaymentIntent a charge belongs to.
     */
    private function contractOf(WebhookEvent $event): ?PaymentContractInterface
    {
        $contractId = $this->parser->extractContractIdFromMetadata($event);
        $contract = $contractId === null ? null : $this->contracts->findById($contractId);
        if ($contract !== null) {
            return $contract;
        }

        foreach ([$event->getObjectId(), $this->parser->extractPaymentIntentIdFromCharge($event)] as $providerOrderId) {
            if ($providerOrderId === null || $providerOrderId === '') {
                continue;
            }
            $contract = $this->contracts->findByProviderOrderId($providerOrderId);
            if ($contract !== null) {
                return $contract;
            }
        }

        return null;
    }
}
