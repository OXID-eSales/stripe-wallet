# Developer Documentation

**Module:** Stripe Payment Module for OXID eShop 7.4+
**Module ID:** `oe_payments_stripe_wallet`
**Namespace:** `OxidEsales\Payments\Stripe\`

---

## Two Modules, One System

```
┌────────────────────────────────────────────────────────┐
│                    stripe module                       │
│  Namespace: OxidEsales\Payments\Stripe\               │
│  Role: Stripe-specific controllers, adapters, handlers │
│                                                        │
│  Implements interfaces defined by payment-component    │
│                         ↓ depends on                   │
├────────────────────────────────────────────────────────┤
│                  payment-component                     │
│  Namespace: OxidEsales\PaymentComponent\               │
│  Role: Provider-agnostic contracts, events, repos      │
│                                                        │
│  Defines: Interfaces, Domain Models, Event System      │
│  Owns: All 6 database tables, all migrations           │
└────────────────────────────────────────────────────────┘
```

The **stripe** module never touches the database schema directly. All tables and migrations belong to **payment-component**. Stripe implements interfaces, registers event handlers, and wires everything via `services.yaml`.

---

## Directory Structure (stripe module)

```
src/Stripe/
├── Adapter/            # StripeAdapter (+ sub-interfaces, DTOs, helpers); the shop/session adapters are payment-base's
├── Command/            # CLI commands (backfill, idempotency prune, stale-checkout sweep); OXPAID reconciliation is payment-base's
├── Controller/         # Payment, Order, Webhook, Admin controllers
├── Core/               # Events (onActivate), ViewConfig, StripeDefinitions
├── EventSystem/
│   ├── Event/          # Stripe-specific events
│   └── Handler/        # Stripe event handlers
├── Model/              # OXID model extensions (Order, Payment)
├── Service/            # Business logic services (checkout, capture, refund)
├── Webhook/            # Webhook parsing and processing
└── WebhookHandler/     # Individual webhook event handlers
```

---

## Document Index

| # | Document | What It Covers |
|---|----------|---------------|
| 1 | [Module Principles](01-module-principles.md) | Contract-first model, event-driven architecture, handler registration, design patterns |
| 2 | [Payment-Component Dependency](02-payment-component-dependency.md) | What payment-component provides, interface mappings, services.yaml wiring, database schema |
| 3 | [Extending the Stripe Module](03-extending-the-stripe-module.md) | 6 extension patterns with code examples, full subscription/booking examples, testing, pitfalls |
| 4 | [Money & Amounts](04-money-and-amounts.md) | Integer minor units vs OXID floats, `AmountConverter`, `CapturableAmount`, refund math, `Money` comparisons |
| 5 | [Headless Checkout over GraphQL](05-headless-graphql-checkout.md) | The three mutations, the sealed publishable-key exchange, webhook vs return, rights, errors, how to build another frontend or another provider, how the flow maps to the OXID third-party-payments models (standard / express / own workflow), tested versions |
| 7 | [Legacy Order Migration](07-legacy-order-migration.md) | `stripe:migrate-legacy-orders`: what the old `oxid-esales/stripe-module` leaves per order, what the Payment tab needs, assessment rules, contract walk, data mapping, what is not migrated, the open pre-migration refund gap, local run, tests |
| 8 | [Legacy Customer Migration](08-legacy-customer-migration.md) | `stripe:migrate-legacy-customers`: pre-scoping rows and `oxuser.STRIPECUSTOMERID` into the scoped customer mapping; scope found by asking Stripe, ignore-existing, batching, pacing, retry, circuit breaker, resume, exit codes |

---

## Prerequisites

- PHP 8.2+ with Composer
- OXID eShop 7.4+ with module system
- Familiarity with SOLID principles and dependency injection
- Understanding of Symfony DI container and service tagging
- Basic knowledge of Stripe API concepts (PaymentIntents, Checkout Sessions)

---

## Related Documentation

- **Architecture reference:** [`docs/architecture/`](../architecture/) — detailed system design (5 documents)
- **Merchant documentation:** [`docs/for_merchant/`](../for_merchant/) — configuration and usage
- **OXID module development:** [OXID eShop Module Docs](https://docs.oxid-esales.com/developer/en/latest/development/modules_components_themes/)
