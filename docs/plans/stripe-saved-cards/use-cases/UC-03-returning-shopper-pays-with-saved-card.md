# UC-03: Returning shopper pays with a saved card

## Actors
- Returning logged-in shopper — has a card saved through UC-02
- stripe-wallet — passes the same Stripe Customer again
- Stripe Checkout — lists the Customer's cards that may be redisplayed

## Preconditions
- UC-02 happened for this user in the same shop scope (same Stripe account, same mode)
- Saved cards ON

## Main flow
1. Shopper logs in and checks out again with a Stripe payment method.
2. `StripeCustomerService` returns the SAME `cus_` as last time (UC-05 scope match).
3. The Checkout Session carries `customer` and the default redisplay filter (no `allow_redisplay_filters` → Stripe shows only `allow_redisplay = always`).
4. Stripe Checkout shows the saved card (brand, last4, expiry) pre-selected; shopper pays with it without typing card data.

## Exceptions
- Cards with `allow_redisplay = limited | unspecified` (saved outside this flow, e.g. by the legacy module) are NOT shown — deliberately; that is phase 2 (legacy adapter).
- Another logged-in user never sees this user's cards: the `cus_` is looked up by the session user id only.
- Same user in another subshop on another Stripe account, or the same shop switched test ↔ live → a different scope → a different (possibly new) `cus_`; the saved card of the other scope is not shown and NOT lost (UC-05).
- Apple Pay / Google Pay are never listed as saved methods (Stripe Checkout behaviour) — no action needed.

## Acceptance Criteria
- [x] **AC-01:** Given a user with a stored `cus_` for scope S and saved cards ON, When the Checkout Session is built in scope S, Then `customer` equals that stored `cus_` and no new Stripe Customer is created.
- [x] **AC-02:** Given saved cards ON, When the Checkout Session is built, Then `saved_payment_method_options` does NOT contain `allow_redisplay_filters` (Stripe default: `always` only).
- [x] **AC-03:** Given user A saved a card, When user B (logged in) checks out in the same shop, Then B's session carries B's own `cus_` (or none), never A's.
- [ ] **AC-04:** Given a card saved in UC-02, When the same shopper starts a second checkout on the live shop, Then Stripe Checkout lists that card (last4 visible) and the payment with it finishes the order.

## Files to implement
- `src/Stripe/Service/CheckoutSessionService.php` — no `allow_redisplay_filters` (explicitly asserted)
- `src/Stripe/Service/StripeCustomerService.php` — reuse path covered by UC-05 scope lookup
