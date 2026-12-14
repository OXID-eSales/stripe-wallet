# UC-02: Logged-in shopper saves a card in Stripe Checkout

## Actors
- Logged-in shopper — pays by card and ticks "save my card" in Stripe Checkout
- Guest shopper — pays without an account
- stripe-wallet — resolves the Stripe Customer and builds the Checkout Session
- Stripe — tokenizes the card and attaches the PaymentMethod to the Customer (`allow_redisplay: always`)

## Preconditions
- UC-01: "Saved cards" is ON in the active shop
- UC-05: customer mapping is scoped per provider + scope

## Main flow
1. Shopper (logged in, `oxuser` from the server-side session) places an order with a Stripe payment method (classic checkout or OPC; hosted or embedded Checkout).
2. `StripeCheckoutSessionHandler::resolveCustomerId()` sees saved cards ON (or e-mail prefill ON) and a real user id from the event context.
3. `StripeCustomerService::resolveStripeCustomerId()` returns the user's `cus_` for the active scope, creating it on first use (UC-05).
4. `CheckoutSessionService::createSession()` sends `customer` and, because saved cards are ON, `saved_payment_method_options[payment_method_save] = enabled`.
5. Stripe Checkout shows the "save" checkbox; the shopper ticks it and pays.
6. Stripe stores the card on the Customer with `allow_redisplay: always`. The shop stores nothing card-related.

## Exceptions
- Guest (no user id, or a user without a password = guest account in OXID) → no customer, no `payment_method_save`; checkout proceeds exactly as today.
- Saved cards OFF but e-mail prefill ON → `customer` is still sent (e-mail prefill, today's behaviour) but WITHOUT `payment_method_save` — no save checkbox.
- Stripe Customer resolution fails (timeout, 5xx) → logged, checkout continues without a customer (today's fail-open behaviour), no save checkbox.
- The user id always comes from the server session (event context). No request parameter can name a user id or a `cus_` (IDOR guard).

## Acceptance Criteria
- [ ] **AC-01:** Given saved cards ON and a logged-in user, When the Checkout Session is built, Then the params contain `customer = <that user's cus_ in the active scope>` and `saved_payment_method_options.payment_method_save = 'enabled'`.
- [ ] **AC-02:** Given saved cards ON and a guest checkout, When the Checkout Session is built, Then the params contain neither `customer` nor `saved_payment_method_options`, and `StripeCustomerService` is never called.
- [ ] **AC-03:** Given saved cards OFF and e-mail prefill ON, When the Checkout Session is built for a logged-in user, Then `customer` is sent and `saved_payment_method_options` is absent.
- [ ] **AC-04:** Given saved cards ON and Stripe answers 500 on customer retrieval, When the Checkout Session is built, Then the session is created without `customer`/`saved_payment_method_options` and the error is logged with the user id — the stored mapping is NOT overwritten.
- [ ] **AC-05:** Given saved cards ON, When a logged-in shopper ticks "save" in Stripe Checkout (test card 4242…) and pays, Then the order is finished and the Stripe Customer of that user has the card attached with `allow_redisplay = always`.

## Files to implement
- `src/Stripe/EventSystem/Handler/StripeCheckoutSessionHandler.php` — gate on `areSavedCardsEnabled() || shouldProvideCustomerEmail()`; guest detection; pass "saved cards" flag on
- `src/Stripe/Service/CheckoutSessionService.php`, `src/Stripe/Service/CheckoutSessionServiceInterface.php` — `saved_payment_method_options` only when saved cards are ON
