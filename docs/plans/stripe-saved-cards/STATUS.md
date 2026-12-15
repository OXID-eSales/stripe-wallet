# STATUS: stripe-saved-cards

| Task | Name | Status | Notes |
|------|------|--------|-------|
| TASK-T01 | Smoke RED | DONE | RED for the stated reasons |
| TASK-001 | Bump payment-base pin | BLOCKED | needs the payment-base tag |
| TASK-002 | Setting blStripeSavedCards + admin texts | DONE | |
| TASK-003 | areSavedCardsEnabled() per shop | DONE | |
| TASK-004 | One-time upgrade carry-over | DONE | marker in oxconfig, not a module setting |
| TASK-005 | StripeCustomerScope | DONE | |
| TASK-006 | StripeCustomerService scoped resolve | DONE | lazy adoption, race, resource_missing per scope |
| TASK-007 | Handler gate | DONE | guests: prefill only, never saved cards |
| TASK-008 | Session params save + remove | DONE | |
| TASK-009 | Merchant docs + CHANGELOG | DONE | docs/for_merchant/04-saved-cards.md |
| TASK-T02 | PHPUnit GREEN | DONE | 1691/1691 |
| TASK-T03 | Security | DONE | 4/4 |
| TASK-T04 | E2E on pay1 | BLOCKED | needs deploy of both branches to pay1 |

Plan gap: OPC / headless path (StripePaymentHandler) passes no Stripe customer — amendment needed.

STRP-189 (2026-12-15): the OPC / headless gap is closed on branch feat/STRP-189-opc-saved-cards — StripeCheckoutCustomerResolver is the one customer rule of classic, OPC and headless sessions.
