# UC-05: Stripe customer resolved per Stripe scope (account + mode)

## Actors
- stripe-wallet — SUPPLIES the scope (`<Stripe account id>:<live|test>`) and decides which customer id is valid in it
- payment-base — STORES and USES the mapping (user, provider, scope); plan `payment-customer-scope` in the payment-base repository (dependency, not part of this plan)
- Merchant — switches test ↔ live, runs subshops on different Stripe accounts

## Preconditions
- payment-base with the scoped mapping (`findByUserId(user, provider, scope)`, `findPreScoping(user)`, `PaymentCustomerAlreadyExistsException`) is released and pinned
- Rows written before that release are "pre-scoping" rows (provider `''`, scope `''`)

## Main flow
1. `StripeCustomerScope::current()` returns `<ShopStripeAccountInterface::id()>:<live|test>` for the active shop.
2. `StripeCustomerService::resolveStripeCustomerId()` looks the mapping up by (user, `stripe`, scope).
3. Hit → the stored `cus_` is verified (existing retrieve call) and reused.
4. Miss → LAZY adoption: if the user has a pre-scoping row and Stripe confirms its `cus_` in the current scope (the same single retrieve today's code already makes), the row is assigned (`stripe`, scope) and reused — cards saved before the update stay available.
5. Otherwise a Stripe Customer is created and a NEW row for that scope is inserted — never overwriting another scope's row.
6. The resolution sits in one private step a phase-2 legacy adapter can precede (e.g. `oxuser.STRIPECUSTOMERID`), without changing this flow.

## Upgrade principle (operator decision 2026-12-14)
No bulk job and no Stripe call at update time; existing `cus_` ids are adopted one by one at each user's next checkout.

## Exceptions
- Account id unknown (`id()` empty) → `StripeCustomerScopeUnknownException`; the handler logs it and continues without a customer (fail closed for the mapping, fail open for the checkout).
- `resource_missing` for a scoped row's `cus_` (deleted in the Dashboard) → a new Customer replaces THAT row only.
- Pre-scoping row whose `cus_` is `resource_missing` in the current scope → left untouched (it may belong to the other mode/account), a new scoped row is created.
- Any other Stripe error → rethrown, mapping untouched (existing F10 rule).
- Two parallel checkouts of one user in one scope → `PaymentCustomerAlreadyExistsException` on the second insert; the service re-reads and returns the winner's `cus_`.

## Acceptance Criteria
- [ ] **AC-01:** Given user U has a row for (`stripe`, `acct_A:test`), When the active scope is `acct_A:test`, Then that `cus_` is returned and no Customer is created; When the scope is `acct_A:live`, Then a new row for `acct_A:live` is inserted and the `acct_A:test` row is unchanged.
- [ ] **AC-02:** Given the shop is switched from test to live and back, When the same user checks out in each mode, Then each mode reuses its own `cus_` and no Stripe Customer is created on the way back to test.
- [ ] **AC-03:** Given subshop 1 on `acct_A` and subshop 2 on `acct_B` sharing a mall user, When the user checks out in both, Then two rows exist (`acct_A:<mode>`, `acct_B:<mode>`) and neither `cus_` is ever sent to the other account.
- [ ] **AC-04:** Given a pre-scoping row whose `cus_` exists in the current scope, When the user checks out, Then the row is assigned (`stripe`, scope) and its `cus_` reused (no new Customer); Given the `cus_` is `resource_missing` in the current scope, Then the pre-scoping row is left as is and a new scoped row is created.
- [ ] **AC-05:** Given `ShopStripeAccountInterface::id()` is empty, When a logged-in user checks out with saved cards ON, Then no Stripe Customer is created, no row is written, the checkout proceeds without `customer`, and a warning names the missing account id.
- [ ] **AC-06:** Given the repository raises `PaymentCustomerAlreadyExistsException` on insert, When the service resolves the customer, Then it returns the `cus_` of the row that won and does not keep the Customer it just created in any mapping.

## Files to implement
- `src/Stripe/Service/StripeCustomerScopeInterface.php`, `src/Stripe/Service/StripeCustomerScope.php` (new)
- `src/Stripe/Service/StripeCustomerService.php`, `src/Stripe/Service/StripeCustomerServiceInterface.php` — scoped resolve, lazy adoption, race
- `services.yaml` — wire `StripeCustomerScopeInterface`
- `composer.json` / `composer.lock` — payment-base pin to the release of `payment-customer-scope`
