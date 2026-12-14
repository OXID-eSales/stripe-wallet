# stripe-saved-cards

STRP-188 phase 1: native saved cards (card tokenization) in stripe-wallet. A logged-in shopper can save a card in
Stripe Checkout, pay with it next time and remove it; guests never get a Stripe Customer. stripe-wallet supplies the scope
`<account>:<live|test>` for the user ↔ Stripe customer mapping, so test/live switches and subshops on different
accounts never lose or leak cards. Storing the scoped mapping is payment-base's job: plan `payment-customer-scope` in
the payment-base repository (own branch `feat/payment-customer-scope`) — no payment-base code is changed here.

Out of scope (phase 2, separate plan): adapter for cards vaulted by the legacy `oxid-esales/stripe-module`
(`oxuser.STRIPECUSTOMERID`, `card_` sources, `allow_redisplay` of old cards).

Upgrade principle: a shop behaves exactly as before the update until the merchant changes a setting; data changes are
lazy; no Stripe call during activation or migration.

- Use cases: `use-cases/UC-01..UC-05` (23 ACs)
- Sprint: `sprints/sprint-01-stripe-saved-cards.md`
- Test matrix: `.test-matrix.md`
- Jira: STRP-188 (nothing posted to Jira without operator approval)

## Status

Version: 1.0.0
Depends-on: [payment-base:payment-customer-scope]
