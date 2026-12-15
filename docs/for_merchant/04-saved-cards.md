# Saved cards

**For:** shops whose returning customers should pay without typing their card again.

**Result:** a logged-in customer can save a card in Stripe Checkout, pay with it at the next order and remove it again.
The card is stored by Stripe, never in the shop.

---

## Table of Contents

1. [Switching it on](#switching-it-on)
2. [What the customer sees](#what-the-customer-sees)
3. [Who gets saved cards](#who-gets-saved-cards)
4. [Test and live mode, subshops](#test-and-live-mode-subshops)
5. [Switching it off](#switching-it-off)
6. [After the update](#after-the-update)
7. [Questions](#questions)

---

## Switching it on

1. Extensions → Modules → Stripe → **Settings** → **General**.
2. Tick **Saved cards for logged-in customers** and save.
3. The shop's Stripe account must be known to the module: press **Create webhooks** once if you have not done so yet.

The setting is per shop. It is independent of **Send customer email address to Stripe**.

## What the customer sees

All of it happens on Stripe's own checkout page (hosted or embedded) — in the classic checkout, the one-page
checkout and headless storefronts alike:

| Order | What Stripe Checkout shows |
|---|---|
| First order | a "save my card" checkbox under the card form; nothing is saved unless the customer ticks it |
| Next orders | the saved card (brand, last four digits, expiry), ready to pay with |
| Any order | a remove action next to each saved card |

Only cards the customer saved this way are shown again.

## Who gets saved cards

- **Logged-in customers with an account.** The card belongs to the customer's account in this shop.
- **Not guests.** A guest order never offers "save my card": a guest cannot come back to it.
- **Only the customer who is logged in.** The module looks the customer up from the shop's own session; nothing a
  browser sends can point to another customer's cards.

## Test and live mode, subshops

A Stripe customer exists in one Stripe account and one mode. The module keeps one customer per shop account and mode:

- Switching between **test** and **live** gives the customer the customer of that mode. Cards saved in the other mode
  are not shown — and not lost: they are there again when you switch back.
- **Subshops on different Stripe accounts** each have their own customer; a card saved in one subshop is never offered in
  another shop's account.

## Switching it off

Untick the setting. Stripe Checkout stops offering "save my card" and stops showing saved cards. The cards stay at
Stripe; to delete them, open the customer in the Stripe Dashboard.

## After the update

- **Nothing to do.** The update makes no call to Stripe and needs no manual step.
- A shop that had **Send customer email address to Stripe** switched on already offered "save my card" to its
  customers. On the first activation after the update **Saved cards** is switched on for that shop, so customers keep
  the checkbox they know. From then on the two settings are independent and your choice is kept.
- New with this release: customers can remove a saved card in Stripe Checkout.
- Customers who already saved a card keep it: the module takes over their Stripe customer at their next order.

## Questions

**Are card numbers stored in the shop?** No. Stripe stores the card; the shop keeps only the id of the customer at
Stripe.

**Does this bring back cards saved with the old Stripe module (`oxid-esales/stripe-module`)?** Not yet. That is a
separate step, planned after this one.
