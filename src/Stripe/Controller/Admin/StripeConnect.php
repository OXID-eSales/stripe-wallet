<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Stripe\Controller\Admin;

use OxidEsales\Eshop\Application\Controller\Admin\AdminController;
use OxidEsales\EshopCommunity\Internal\Container\ContainerFactory;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\PaymentBase\GraphQL\Admin\Service\PaymentRightsProvider;
use OxidEsales\PaymentBase\Payment\AdminAccessDeniedException;
use OxidEsales\PaymentBase\Payment\AdminChannelInterface;
use OxidEsales\Payments\Stripe\Core\ConnectOnboarding;
use OxidEsales\Payments\Stripe\Service\ConnectTicketInterface;

/**
 * Admin controller that starts a "Connect with Stripe" onboarding (STRP-187).
 *
 * The admin's Connect button lands here (GET, stoken). For an admin holding the payment CONFIG right it issues the
 * one-time ticket of this shop and mode and sends the browser to the Connect middleware with the way back
 * (ConnectOnboarding::wayBack): the shop's own frontend URL, where StripeConnectReturnController stores the keys the
 * middleware POSTs against that ticket. No admin session leaves the admin.
 */
class StripeConnect extends AdminController
{
    /** @var string */
    protected $_sThisTemplate = '@oe_payments_stripe_wallet/admin/stripe_connect.html.twig';

    private ConnectTicketInterface $connectTicket;
    private AdminChannelInterface $adminChannel;

    /**
     * Resolve collaborators once from the DI container.
     *
     * WHY init() and not __construct(): OXID admin controllers extend a virtual
     * parent class built at runtime; constructor DI is not available. init()
     * is the earliest safe resolution point per R-4.2.
     * Test subclasses bypass init() entirely and call initializeCollaborators()
     * directly with mocked dependencies.
     */
    public function init(): void
    {
        parent::init();

        $container = ContainerFactory::getInstance()->getContainer();

        /** @var ConnectTicketInterface $connectTicket */
        $connectTicket = $container->get(ConnectTicketInterface::class);

        /** @var AdminChannelInterface $adminChannel */
        $adminChannel = $container->get('stripe.admin_channel');

        $this->initializeCollaborators($connectTicket, $adminChannel);
    }

    /**
     * Init seam — test subclasses bypass parent::init() and call
     * this directly with mocked collaborators.
     */
    protected function initializeCollaborators(
        ConnectTicketInterface $connectTicket,
        AdminChannelInterface $adminChannel
    ): void {
        $this->connectTicket = $connectTicket;
        $this->adminChannel = $adminChannel;
    }

    /**
     * Start of the onboarding: redirects to the Connect middleware, or renders the error page.
     *
     * @return false|void
     */
    public function stripeStartOnBoarding()
    {
        if (!Registry::getSession()->checkSessionChallenge()) {
            return false;
        }

        $mode = $this->requestedMode();
        if ($mode === '' || !$this->mayOnboard()) {
            $this->showError();
            return;
        }

        $config = Registry::getConfig();
        $wayBack = ConnectOnboarding::wayBack(
            (string) $config->getSslShopUrl(),
            $this->connectTicket->issue($mode),
            $mode,
            (int) $config->getShopId()
        );
        $this->redirectTo(ConnectOnboarding::middlewareUrl($mode, $wayBack));
    }

    private function mayOnboard(): bool
    {
        try {
            $this->adminChannel->requireRight(PaymentRightsProvider::CONFIG);
        } catch (AdminAccessDeniedException) {
            return false;
        }

        return true;
    }

    private function requestedMode(): string
    {
        $mode = $this->requestParameter('mode');

        return ConnectOnboarding::isMode($mode) ? $mode : '';
    }

    private function showError(): void
    {
        $viewData = $this->getViewData();
        $viewData['blIsSuccess']    = false;
        $viewData['backToAdminUrl'] = $this->getViewConfig()->getSslSelfLink();
        $this->setViewData($viewData);
    }

    /**
     * Protected seam: a request parameter.
     */
    protected function requestParameter(string $name): string
    {
        $value = Registry::getRequest()->getRequestEscapedParameter($name);

        return is_string($value) ? $value : '';
    }

    /**
     * Protected seam: the redirect that ends the request.
     */
    protected function redirectTo(string $url): void
    {
        Registry::getUtils()->redirect($url, false, 302);
    }
}
