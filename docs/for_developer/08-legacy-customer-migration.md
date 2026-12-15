# Legacy Stripe customer migration (STRP-188 phase 2)

`bin/oe-console stripe:migrate-legacy-customers` moves Stripe customer ids that live outside the scoped customer
mapping into it, so the saved cards of those customers are offered at checkout without waiting for each user's next
order.

## What it migrates

| Source (`--source`) | Where the id lives | Written by |
|---|---|---|
| `pre-scoping` | `oe_payments_customer` rows with `OXPROVIDER = ''` and `OXSCOPE = ''` | this module before `payment-customer-scope` |
| `legacy-module` | `oxuser.STRIPECUSTOMERID` | the legacy `oxid-esales/stripe-module` |

The target is one `oe_payments_customer` row per (user, `stripe`, `<account>:<live\|test>`), the scope the checkout
resolves (`StripeCustomerScope`). Pre-scoping rows are processed first and are assigned the scope in place
(the same step the checkout's lazy adoption takes); legacy ids get a new row. The source column and rows stay as they
are.

## How the scope of a legacy id is found

A `cus_` id names no mode and no account. Every candidate is checked with **one** `GET /v1/customers/{id}` with the
active shop's key:

| Stripe answers | Outcome | Written |
|---|---|---|
| the customer | `migrated` | yes |
| the customer, `deleted: true` | `deleted` | no |
| `resource_missing` | `not_in_scope` (other mode or account) | no |
| 429 / 5xx / 409 / connection | retried, then `failed` | no |
| 401 / 403 | `failed`, the run aborts | no |

Run the command once per mode (switch test/live) and once per subshop with its own Stripe account
(`--shop-id=<id>`). Ids that belong to the other mode are migrated by the run in that mode.

## Ignore existing, idempotent, resumable

- A user who already has a row for (`stripe`, scope) is never a candidate: the candidate query excludes them.
- A customer id belongs to one shop user. An id another user already has in this scope (or that an earlier candidate
  of the same batch just got) is `claimed_by_other_user` and not written: sharing it would show the first user's
  saved cards to the second. Legacy data can hold such duplicates (copied or merged accounts); resolve them by hand
  from the report. The check is one query per batch; `oe_payments_customer.OXPAYMENTCUSTOMERID` has no index, so on
  very large tables an index `(OXPROVIDER, OXSCOPE, OXPAYMENTCUSTOMERID)` in payment-base speeds it up.
- A row a checkout writes while the command runs wins: the unique key (user, provider, scope) rejects the insert and
  the candidate is `already_mapped`. A pre-scoping row adopted by a checkout in the meantime is left alone too.
- Re-running is always safe. Ctrl+C / SIGTERM finish the current candidate and print `--source=… --after=<user id>`;
  without `--after` the next run starts from the beginning and, after `--apply`, finds only what is still open (plus
  the `not_in_scope` / `deleted` ids, checked again).
- The graceful stop needs `ext-pcntl` (the command says at start whether it is there). Without it Ctrl+C / SIGTERM
  end the process at once - still safe: every write commits on its own, the lock dies with the connection and the
  last report line may be missing; re-run to continue.
- One run per scope at a time: MySQL `GET_LOCK` (released when the connection dies). A second run exits with code 2.

## Large data

- Keyset pagination by user id (`--batch-size`, default 500): each batch is one range read, no OFFSET.
- Each write commits on its own; no transaction spans a batch on a running shop.
- Stripe calls are paced (`--rate`, default 20/s). The live checkout shares the account's limit (100 read
  requests/s live, 25 in test mode), so keep the rate well below it.
- Transient errors are retried `--max-retries` times (default 5) with exponential backoff and jitter
  (1 s, 2 s, 4 s … max 30 s).
- Circuit breaker: `--max-consecutive-failures` (default 50) failures in a row abort the run (Stripe or the database
  is down); an invalid key aborts at once.
- Memory does not grow with the data: the report keeps counters and the first 100 failures; the per-candidate detail
  goes to `--report-file` (JSON lines, appended: `origin`, `userId`, `customerId`, `status`, `detail`, `stripeCalls`
  - ids only, no e-mail or name). A dry run additionally remembers the users its pre-scoping pass counted.

At 20 calls/s a run checks about 72 000 customers per hour.

## Recommended procedure

```bash
# 1. dry run on a sample: Stripe is asked, nothing is written
bin/oe-console stripe:migrate-legacy-customers --limit=500 --report-file=/tmp/stripe-customers-dry.jsonl

# 2. full run
bin/oe-console stripe:migrate-legacy-customers --apply --report-file=/var/log/stripe-customers.jsonl

# 3. the other mode / other subshops
bin/oe-console stripe:migrate-legacy-customers --apply --shop-id=2
```

Exit codes: `0` done, `1` failures or aborted, `2` could not start (lock held, Stripe account unknown - register the
webhook first), `130` interrupted.

## Not covered

Cards the legacy module vaulted as Sources (`card_…`) or without `allow_redisplay = always` are attached to the
customer but are not shown by Stripe Checkout's saved-payment-method list; migrating the customer id does not change
that.
