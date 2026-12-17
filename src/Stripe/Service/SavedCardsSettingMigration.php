<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Service;

use OxidEsales\EshopCommunity\Internal\Framework\Module\Facade\ModuleSettingServiceInterface;
use OxidEsales\Payments\Stripe\GraphQL\Admin\Service\ModuleConfVarsInterface;
use OxidEsales\Payments\Stripe\Module;
use Psr\Log\LoggerInterface;

/**
 * stripe-saved-cards (STRP-188) UC-01: "Send customer email address to Stripe" used to offer the "save card" checkbox
 * as a side effect; "Saved cards" is now its own setting. On the first activation after the update a shop that had the
 * e-mail setting on gets "Saved cards" on too, so it keeps the checkbox its customers know. Once per shop: a marker in
 * oxconfig (not a module setting, so not shown in the admin form) records that the carry-over ran, and the merchant's
 * later choice is never overwritten. No Stripe call.
 *
 * Only a shop that already had a Stripe key: the e-mail setting is on by default since STRP-188 (prefill), so a fresh
 * install - first activated before Connect gives it a key - has it on without ever having offered "save card".
 *
 * @since stripe-saved-cards v1.0.0
 */
final class SavedCardsSettingMigration
{
    public const MARKER = 'sStripeSavedCardsCarriedOver';
    private const EMAIL_SETTING = 'blStripeProvideCustomerEmailAddress';
    private const SAVED_CARDS_SETTING = 'blStripeSavedCards';
    private const SECRET_KEY_SETTINGS = ['sStripeLiveToken', 'sStripeTestToken'];

    public function __construct(
        private readonly ModuleSettingServiceInterface $settings,
        private readonly ModuleConfVarsInterface $vars,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function migrate(): void
    {
        if ($this->vars->read(self::MARKER) !== '') {
            return;
        }

        $carried = $this->settings->getBoolean(self::EMAIL_SETTING, Module::MODULE_ID)
            && !$this->settings->getBoolean(self::SAVED_CARDS_SETTING, Module::MODULE_ID)
            && $this->hasStripeKey();
        if ($carried) {
            $this->settings->saveBoolean(self::SAVED_CARDS_SETTING, true, Module::MODULE_ID);
        }
        $this->vars->write(self::MARKER, '1');

        $this->logger->info('Saved cards setting carried over from the e-mail setting', [
            'saved_cards_switched_on' => $carried,
        ]);
    }

    private function hasStripeKey(): bool
    {
        foreach (self::SECRET_KEY_SETTINGS as $name) {
            if (trim($this->settings->getString($name, Module::MODULE_ID)->toString()) !== '') {
                return true;
            }
        }

        return false;
    }
}
