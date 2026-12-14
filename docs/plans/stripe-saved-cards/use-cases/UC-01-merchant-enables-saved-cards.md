# UC-01: Merchant enables saved cards

## Actors
- Merchant — switches the feature on/off per shop in the Stripe module settings
- stripe-wallet — reads the setting when it builds a Checkout Session

## Preconditions
- stripe-wallet is active in the shop and connected to a Stripe account
- The shop's Stripe account id is known (`ShopStripeAccountInterface::id()`, stored when the webhook is registered)

## Main flow
1. Merchant opens Extensions → Modules → Stripe → Settings → group `STRIPE_GENERAL`.
2. Merchant sees a new checkbox "Saved cards" (`blStripeSavedCards`, default off), with a help text: the shopper's card is stored by Stripe (never in the shop), only after the shopper ticks "save" in Stripe Checkout, only for logged-in customers.
3. Merchant ticks it and saves.
4. `ModuleConfigurationService::areSavedCardsEnabled()` answers true for that shop only.

## Upgrade principle (operator decision 2026-12-14)
The transition must be as light as possible for a shop already running the module: after the update the shop behaves
exactly as before until the merchant changes a setting. No manual step, no bulk job, no Stripe API call during
activation or migration.

## Exceptions
- The setting is per shop: switching it on in subshop 2 does not switch it on in subshop 1.
- Upgrade: a shop that had `blStripeProvideCustomerEmailAddress = 1` before this release got the "save card" checkbox as a side effect. On upgrade `blStripeSavedCards` takes that value once (only while it was never set), so the merchant does not silently lose the feature; afterwards the two settings are independent.
- Upgrade, remove action: a shop upgraded with saved cards taken over from the e-mail setting gets `payment_method_remove` too (UC-04) — the only visible change, and an additive one (shoppers can delete what they saved). Documented in the CHANGELOG under "after the update".
- Shop account id unknown (webhook never registered) → the setting can be on, but no customer is created (UC-05 exception) and a warning is logged once per checkout.

## Acceptance Criteria
- [ ] **AC-01:** Given a fresh install, When the merchant opens the Stripe settings, Then "Saved cards" is present in `STRIPE_GENERAL`, unchecked, with DE and EN label + help text.
- [ ] **AC-02:** Given "Saved cards" is ON and "Provide customer e-mail" is OFF, When `areSavedCardsEnabled()` is called, Then it returns true and `shouldProvideCustomerEmail()` still returns false (the settings are independent).
- [ ] **AC-03:** Given "Saved cards" is ON in shop 2 only, When `areSavedCardsEnabled()` runs in shop 1, Then it returns false.
- [ ] **AC-04:** Given a shop upgraded from a version where `blStripeProvideCustomerEmailAddress = 1` and `blStripeSavedCards` was never stored, When the module is activated, Then `blStripeSavedCards` is 1; Given it was stored as 0 by the merchant, Then activation leaves it 0.
- [ ] **AC-05:** Given a shop upgraded with both settings in their pre-update state, When a logged-in user checks out, Then the Checkout Session params equal the pre-update params except the additive `payment_method_remove` when saved cards were taken over (no shop with both settings OFF sees any change), and module activation makes no Stripe API call.

## Files to implement
- `metadata.php` — new setting `blStripeSavedCards` (bool, default `0`, group `STRIPE_GENERAL`)
- `views/admin_twig/de/stripe_lang.php`, `views/admin_twig/en/stripe_lang.php` — label + help text
- `src/Stripe/Service/ModuleConfigurationServiceInterface.php`, `src/Stripe/Service/ModuleConfigurationService.php` — `areSavedCardsEnabled(): bool`
- `src/Stripe/Core/Events.php` — one-time upgrade copy (AC-04)
