# UC-04: Shopper removes a saved card

## Actors
- Logged-in shopper — removes a card they no longer want stored
- Stripe Checkout — offers the remove action and detaches the PaymentMethod

## Preconditions
- UC-03: Stripe Checkout lists at least one saved card for the shopper
- Saved cards ON

## Main flow
1. The Checkout Session carries `saved_payment_method_options[payment_method_remove] = enabled`.
2. Stripe Checkout shows a remove action next to each saved card.
3. Shopper removes a card; Stripe detaches it from the Customer.
4. The next checkout no longer lists it. The shop stores nothing, so nothing to clean up.

## Exceptions
- Saved cards OFF (only e-mail prefill ON) → `payment_method_remove` is not sent (nothing to manage).
- Guest → no customer, no remove action.
- Merchant switches saved cards OFF later → cards stay on the Stripe Customer but are no longer offered; documented in the merchant docs (removal in the Stripe Dashboard if wanted).

## Acceptance Criteria
- [x] **AC-01:** Given saved cards ON and a logged-in user, When the Checkout Session is built, Then `saved_payment_method_options.payment_method_remove = 'enabled'`.
- [x] **AC-02:** Given saved cards OFF and e-mail prefill ON, When the Checkout Session is built, Then `saved_payment_method_options` is absent (neither save nor remove).
- [ ] **AC-03:** Given a saved card on the live shop, When the shopper removes it in Stripe Checkout and starts a new checkout, Then the card is no longer listed.

## Files to implement
- `src/Stripe/Service/CheckoutSessionService.php` — `payment_method_remove = enabled` next to `payment_method_save`
- `docs/for_merchant/04-saved-cards.md` — what happens on removal / when the setting is switched off
