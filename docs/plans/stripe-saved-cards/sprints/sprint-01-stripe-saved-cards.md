# Sprint 01 — stripe-wallet: saved cards (UC-01..UC-05)

Repository: stripe-wallet, branch `feat/STRP-188-saved-cards` from `b-7.4.x`.
Depends on the payment-base plan `payment-customer-scope` (payment-base repository, branch `feat/payment-customer-scope`),
released as a tag — TASK-001 bumps the pin. No payment-base code is changed from this branch.
Upgrade principle: a shop behaves exactly as before the update until the merchant changes a setting; no Stripe API
call on activation; unscoped customer rows are re-scoped lazily at the user's next checkout.

## TASK-T01: Smoke RED — saved-cards behaviour absent

Context:   docs/plans/stripe-saved-cards/use-cases/UC-02-shopper-saves-card.md
           docs/plans/stripe-saved-cards/use-cases/UC-05-customer-mapping-scoped.md
           tests/Unit/Stripe/Service/CheckoutSessionServiceTest.php
Files:     tests/Unit/Stripe/Service/CheckoutSessionServiceSavedCardsTest.php
           tests/Unit/Stripe/Service/StripeCustomerScopeTest.php
Depends:   —
Estimate:  human=20m | ai=4m
Done when: `phpunit -c tests/phpunit-unit.xml --filter 'SavedCards|StripeCustomerScope'` FAILS because `StripeCustomerScope` does not exist and the session params carry `payment_method_save` without `payment_method_remove` (UC-04 AC-01, UC-05 AC-02 RED).

## TASK-001: Bump payment-base pin

Context:   docs/plans/stripe-saved-cards/use-cases/UC-05-customer-mapping-scoped.md
           composer.json
Files:     composer.json
           composer.lock
Depends:   TASK-T01
Estimate:  human=20m | ai=5m
Done when: `composer show oxid-esales/payment-base` reports the tag released from the payment-base plan `payment-customer-scope` and `grep -n "function findByUserId" vendor/oxid-esales/payment-base/src/Repository/PaymentCustomerRepositoryInterface.php` shows the `(string $userId, string $provider, string $scope)` signature and `findPreScoping` exists (UC-05 AC-01 prerequisite).

## TASK-002: Setting blStripeSavedCards + admin texts

Context:   docs/plans/stripe-saved-cards/use-cases/UC-01-merchant-enables-saved-cards.md
           metadata.php
           views/admin_twig/en/stripe_lang.php
Files:     metadata.php
           views/admin_twig/de/stripe_lang.php
           views/admin_twig/en/stripe_lang.php
Depends:   TASK-T01
Estimate:  human=30m | ai=6m
Done when: `phpunit -c tests/phpunit-unit.xml --filter ModuleMetadata` GREEN and `grep -n blStripeSavedCards metadata.php views/admin_twig/*/stripe_lang.php` shows the setting (group `STRIPE_GENERAL`, default `0`) and DE/EN label + help (UC-01 AC-01).

## TASK-003: areSavedCardsEnabled() per shop

Context:   docs/plans/stripe-saved-cards/use-cases/UC-01-merchant-enables-saved-cards.md
           src/Stripe/Service/ModuleConfigurationService.php
           tests/Unit/Stripe/Service/ModuleConfigurationServiceWebhookSecretTest.php
Files:     src/Stripe/Service/ModuleConfigurationService.php
           src/Stripe/Service/ModuleConfigurationServiceInterface.php
           tests/Unit/Stripe/Service/ModuleConfigurationServiceSavedCardsTest.php
Depends:   TASK-002
Estimate:  human=45m | ai=8m
Done when: `phpunit -c tests/phpunit-unit.xml --filter ModuleConfigurationServiceSavedCardsTest` GREEN — per-shop read, independent of `shouldProvideCustomerEmail()` (UC-01 AC-02, AC-03).

## TASK-004: One-time upgrade carry-over from the e-mail setting

Context:   docs/plans/stripe-saved-cards/use-cases/UC-01-merchant-enables-saved-cards.md
           src/Stripe/Service/LegacyWebhookSecretMigration.php
           src/Stripe/Core/Events.php
Files:     src/Stripe/Service/SavedCardsSettingMigration.php
           tests/Unit/Stripe/Service/SavedCardsSettingMigrationTest.php
           src/Stripe/Core/Events.php
Depends:   TASK-003
Estimate:  human=1h | ai=10m
Done when: `phpunit -c tests/phpunit-unit.xml --filter SavedCardsSettingMigrationTest` GREEN — copies `blStripeProvideCustomerEmailAddress` into `blStripeSavedCards` only while the latter was never stored, per shop, idempotent, no Stripe client touched; `Events::onActivate()` calls it (UC-01 AC-04, AC-05).

## TASK-005: StripeCustomerScope (account id + mode)

Context:   docs/plans/stripe-saved-cards/use-cases/UC-05-customer-mapping-scoped.md
           src/Stripe/Service/ShopStripeAccountInterface.php
           src/Stripe/Service/ModuleConfigurationServiceInterface.php
Files:     src/Stripe/Service/StripeCustomerScopeInterface.php
           src/Stripe/Service/StripeCustomerScope.php
           services.yaml
Depends:   TASK-T01
Estimate:  human=45m | ai=8m
Done when: `phpunit -c tests/phpunit-unit.xml --filter StripeCustomerScopeTest` GREEN — `current()` returns `acct_X:live` / `acct_X:test`; empty account id → named `StripeCustomerScopeUnknownException` (UC-05 AC-02, AC-05).

## TASK-006: StripeCustomerService — scoped resolve, lazy adoption, race

Context:   docs/plans/stripe-saved-cards/use-cases/UC-05-customer-mapping-scoped.md
           src/Stripe/Service/StripeCustomerService.php
           tests/Unit/Stripe/Service/StripeCustomerServiceTest.php
Files:     src/Stripe/Service/StripeCustomerService.php
           src/Stripe/Service/StripeCustomerServiceInterface.php
           tests/Unit/Stripe/Service/StripeCustomerServiceTest.php
Depends:   TASK-001, TASK-005
Estimate:  human=3h | ai=30m
Done when: `phpunit -c tests/phpunit-unit.xml --filter StripeCustomerServiceTest` GREEN — lookup by (user, `stripe`, scope); miss → adopt the pre-scoping row (`findPreScoping`) if retrieve OK, else create + insert a new scoped row; `resource_missing` replaces only that scope's row; other errors rethrown with the mapping untouched; `PaymentCustomerAlreadyExistsException` → re-read and return the winner; resolution goes through one private method a phase-2 adapter can precede (UC-03 AC-01, UC-05 AC-01..AC-06).

## TASK-007: Handler gate — saved cards vs e-mail prefill, guests

Context:   docs/plans/stripe-saved-cards/use-cases/UC-02-shopper-saves-card.md
           src/Stripe/EventSystem/Handler/StripeCheckoutSessionHandler.php
           tests/Unit/Stripe/EventSystem/Handler/StripeCheckoutSessionHandlerTest.php
Files:     src/Stripe/EventSystem/Handler/StripeCheckoutSessionHandler.php
           tests/Unit/Stripe/EventSystem/Handler/StripeCheckoutSessionHandlerTest.php
Depends:   TASK-003, TASK-006
Estimate:  human=1.5h | ai=15m
Done when: `phpunit -c tests/phpunit-unit.xml --filter StripeCheckoutSessionHandlerTest` GREEN — customer resolved when `areSavedCardsEnabled() || shouldProvideCustomerEmail()` and the context user is a registered user (guest = no password → none); the user id comes only from the event context; the saved-cards flag is passed to the session service; resolution errors fail open (UC-02 AC-02, AC-03, AC-04).

## TASK-008: Checkout Session params — save + remove only with saved cards

Context:   docs/plans/stripe-saved-cards/use-cases/UC-03-returning-shopper-pays-with-saved-card.md
           docs/plans/stripe-saved-cards/use-cases/UC-04-shopper-removes-saved-card.md
           src/Stripe/Service/CheckoutSessionService.php
Files:     src/Stripe/Service/CheckoutSessionService.php
           src/Stripe/Service/CheckoutSessionServiceInterface.php
Depends:   TASK-007
Estimate:  human=1h | ai=10m
Done when: `phpunit -c tests/phpunit-unit.xml --filter CheckoutSessionServiceSavedCardsTest` GREEN — saved cards ON: `customer` + `{payment_method_save: enabled, payment_method_remove: enabled}`, no `allow_redisplay_filters`; OFF with customer: `customer` only; no customer: neither (UC-02 AC-01, AC-03, UC-03 AC-02, UC-04 AC-01, AC-02).

## TASK-009: Merchant docs + CHANGELOG

Context:   docs/plans/stripe-saved-cards/use-cases/UC-01-merchant-enables-saved-cards.md
           docs/plans/stripe-saved-cards/use-cases/UC-04-shopper-removes-saved-card.md
           docs/for_merchant/01-installation-configuration.md
Files:     docs/for_merchant/04-saved-cards.md
           docs/for_merchant/README.md
           CHANGELOG.md
Depends:   TASK-008
Estimate:  human=1h | ai=10m
Done when: `grep -n "Saved cards" docs/for_merchant/04-saved-cards.md CHANGELOG.md` finds the setting, guest rule, removal, setting-off behaviour and the "after the update" line (carry-over from the e-mail setting, additive remove action, no manual step) (UC-01 AC-04, AC-05, UC-04 AC-03 docs).

## TASK-T02: PHPUnit GREEN — stripe unit suite

Context:   docs/plans/stripe-saved-cards/.test-matrix.md
           tests/phpunit-unit.xml
Files:     tests/Unit/Stripe/Service/CheckoutSessionServiceTest.php
Depends:   TASK-008
Estimate:  human=1h | ai=10m
Done when: `phpunit -c tests/phpunit-unit.xml` GREEN except failures that also fail on `b-7.4.x` (baseline 2026-12-14: `StripeOrderControllerSecurityTest::testCheckoutSuccessB6RejectsWhenDispatchReturnsFailed`) — UC-01 AC-01..05, UC-02 AC-01..04, UC-03 AC-01..02, UC-04 AC-01..02, UC-05 AC-01..06 covered.

## TASK-T03: Security — IDOR, guests, cross-scope

Context:   docs/plans/stripe-saved-cards/use-cases/UC-02-shopper-saves-card.md
           docs/plans/stripe-saved-cards/use-cases/UC-03-returning-shopper-pays-with-saved-card.md
           docs/plans/stripe-saved-cards/use-cases/UC-05-customer-mapping-scoped.md
Files:     tests/Unit/Stripe/Security/SavedCardsSecurityTest.php
Depends:   TASK-T02
Estimate:  human=1h | ai=12m
Done when: `phpunit -c tests/phpunit-unit.xml --filter SavedCardsSecurityTest` GREEN — a request parameter naming a user id or `cus_` never reaches the session params; a guest never triggers a Stripe Customer call; scope `acct_A` never returns `acct_B`'s `cus_`; user B never gets user A's `cus_` (UC-02 AC-02, UC-03 AC-03, UC-05 AC-03).

## TASK-T04: E2E Playwright — save → reuse → remove on the live shop

Context:   docs/plans/stripe-saved-cards/use-cases/UC-02-shopper-saves-card.md
           docs/plans/stripe-saved-cards/use-cases/UC-04-shopper-removes-saved-card.md
           ../onepage-checkout/tests/e2e/playwright/tests/probes/lane-stripe-end-to-end.spec.ts
Files:     ../onepage-checkout/tests/e2e/playwright/tests/checkout/stripe-saved-cards.spec.ts
Depends:   TASK-T03
Estimate:  human=3h | ai=40m
Done when: `SHOP_URL=https://pay1.oxid.dev ./node_modules/.bin/playwright test tests/checkout/stripe-saved-cards.spec.ts` GREEN on the live shop (test mode, saved cards ON via datagen): a registered user saves 4242… → second checkout lists last4 4242 and finishes the order → card removed → third checkout no longer lists it; a guest checkout shows no save checkbox (UC-02 AC-05, UC-03 AC-04, UC-04 AC-03).

## Execution notes (2026-12-15)

- Done locally on `feat/STRP-188-saved-cards`: TASK-T01, TASK-002..TASK-009, TASK-T02, TASK-T03. Unit suite
  1691/1691 (+28), PHPStan clean, phpcs clean on the changed lines, DI container compiles with `StripeCustomerScope`.
- Tested against payment-base `feat/payment-customer-scope` linked into `vendor/oxid-esales/payment-base` (gitignored;
  the rc3 copy is parked as `vendor/oxid-esales/payment-base.rc3-local-bak`).
- TASK-001 (pin bump) BLOCKED: needs the payment-base tag (operator decision).
- TASK-T04 (E2E on pay1) BLOCKED: needs both branches deployed to pay1 (operator decision); the local shop's web port is
  held by another project's proxy.
- UC-02 guest rule refined: with e-mail prefill ON a guest keeps the customer for the prefill (as before the update) but
  never gets saved cards.
- PLAN GAP: the OPC / headless path (`StripePaymentHandler::createCheckoutSession`) never passes a Stripe customer, so
  saved cards (and the e-mail prefill) reach only the classic checkout (`StripeCheckoutSessionHandler`). Needs a plan
  amendment: one customer rule shared by both paths.

## Sprint estimate summary

| Bucket          | Human  | AI    |
|-----------------|--------|-------|
| Implementation  | 9.83h  | 1.70h |
| Tests           | 5.33h  | 1.10h |
| **Total**       | **15.17h** | **2.80h** |
| Speedup (human ÷ ai) | — | **5.4×** |

## Weryfikacja sprintu

```bash
# php container: cd /var/www/extensions/stripe
/var/www/vendor/bin/phpunit -c tests/phpunit-unit.xml                                   # PHPUnit + Security (baseline failure noted in TASK-T02)
vendor/bin/phpstan analyse -c tests/PhpStan/phpstan.neon --no-progress                  # locally: ../one-page-checkout → ../onepage-checkout path
vendor/bin/phpcs --standard=tests/phpcs.xml src/Stripe/Service src/Stripe/EventSystem
rm -rf /var/www/var/cache/container/* && curl -sk -o /dev/null -w '%{http_code}' https://bartosz.oxiddev.de/   # DI builds (200)
# host: cd ../onepage-checkout/tests/e2e/playwright
SHOP_URL=https://pay1.oxid.dev ./node_modules/.bin/playwright test tests/checkout/stripe-saved-cards.spec.ts   # E2E
make build-dev                                                                          # stripe assets unchanged, build still green
```

**Sprint done when:** all listed commands GREEN.
