# Merchant Documentation

Documentation for merchants, shop administrators, and integration developers.

## Contents

### For Merchants & Shop Administrators

| Document | Description |
|----------|-------------|
| [01-installation-configuration.md](./01-installation-configuration.md) | Complete guide for installing, configuring, and using the Stripe payment module |
| [02-headless-storefronts.md](./02-headless-storefronts.md) | Using Stripe from an app or a separate storefront over GraphQL: setup checklist (including the GraphQL schema cache clear), troubleshooting |
| [02-security-headers.md](./02-security-headers.md) | Security headers for the shop's checkout pages |
| [03-migrating-from-the-legacy-stripe-module.md](./03-migrating-from-the-legacy-stripe-module.md) | Switching from the old Stripe module (`oxid-esales/stripe-module`): keep managing its orders in the Payment tab, step by step, skip reasons, multishop, known limitation |
| [04-saved-cards.md](./04-saved-cards.md) | Saved cards for logged-in customers: switching it on, what Stripe Checkout shows, guests, test/live and subshops, what the update changes |

**Topics covered:**
- System requirements
- Installation via Composer
- Module activation
- Admin panel configuration
- Stripe Dashboard setup
- Payment methods
- Order management
- Refunds
- Troubleshooting
- Going live checklist

## Quick Links

- **Install the module**: See [Installation](./01-installation-configuration.md#installation)
- **Configure API keys**: See [Configuration](./01-installation-configuration.md#configuration)
- **Setup webhooks**: See [Stripe Dashboard Setup](./01-installation-configuration.md#stripe-dashboard-setup)
- **Use an app or a separate storefront**: See [Headless Storefronts](./02-headless-storefronts.md#setup-checklist)
- **Coming from the old Stripe module**: See [Moving from the old Stripe module](./03-migrating-from-the-legacy-stripe-module.md#step-by-step)
- **Let customers save cards**: See [Saved cards](./04-saved-cards.md#switching-it-on)

## Related Documentation

- [Architecture Overview](../../README.md) - Technical architecture documentation
- [Payment Component](https://github.com/OXID-eSales/payment-component) - Core event-driven component

## Support

- **OXID Support**: support@oxid-esales.com
- **GitHub Issues**: https://github.com/OXID-eSales/stripe-wallet/issues
- **Stripe Support**: https://support.stripe.com
