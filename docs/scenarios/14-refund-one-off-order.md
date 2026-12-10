# Scenario 14: A one-off order refunded from the order screen

The admin refunds a paid store order from the order screen of the EVO manager. aFina refunds the
Stripe payment; the refund reaches the sCommerce ledger through a signed webhook. A double click
on **Refund** does not refund twice, and the membership manager cannot refund.

Packages: sCommerce (order screen, payments ledger, `scommerce_payment_refund`), aFina
(`afina_refund`, refunds and `PaymentRefunded`), aFinaStripe (Refunds API, `refund.*` webhooks),
the Stripe Checkout mock.

Output recorded on a live stand (`bin/demo.sh up`); URLs are shown with the default ports. Passwords
come from `bin/demo.sh credentials`. Ids, session ids, payment UUIDs and codes differ on every stand.
The seed already went through this once: `LENS-1004`, Silvia's RAW set, refunded in full with the
form posted twice, recorded below.

## 1. An order to refund

Silvia buys a RAW set by card, as in [scenario 11](11-one-off-pack-purchase.md), or:

```console
$ bin/demo.sh order --as silvia --items RAW-STREET-01:1
```

## 2. Refund on the order screen

Sign in to <http://localhost:8631/manager/> as `admin`, open *Commerce*, then the order. The
*Payments* block lists the card row (`final`, `captured`, `stripe-test`, the PaymentIntent
`pi_local_...`) with an amount field prefilled with the refundable amount and **Refund**. Click it, then **Run** in sCommerce's confirm box; the block says *Sending the
request to the payment provider...*, and after a reload the ledger has a `refund` row.

The seed does the same with the manager's own form, posted a second time as a double click
(`bin/demo.sh refund LENS-1004 rest --twice` for another order):

```text
-- Demo order: refund
  store: order LENS-1004 placed (test, 5.00 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8634/pay/cs_test_Rq026eRxjijTJ6X
  Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
  Stripe mock: paid, the reader returns to http://localhost:8631/thank-you/?order=JKkRI6SyMcWH...
  manager: admin refunds 5.00 EUR of the stripe-test row (5.00 EUR) -> HTTP 200 succeeded: The payment action is completed.
  Stripe mock: signed refund.created -> aFina webhook HTTP 200
  Stripe mock: signed charge.refunded -> aFina webhook HTTP 200
  manager: the same form posted again (double click) -> HTTP 200 succeeded; refunds of this form: 1 at aFina, 1 at the Stripe mock
== Order LENS-1004 (#4, test): 5.00 EUR, silvia.test@example.test, RAW-STREET-01 x1
  aFina      payment e37d8aa5-948d-4a0f-9c11-d924829da49f card captured 5.00 EUR
  refund     5.00 EUR confirmed (aFina), Stripe refund re_local_99ccf2452eba1b26e07da250
  ledger     stripe-test final captured 5.00; stripe-test refund refunded 5.00; captured 5.00, refunded 5.00, outstanding 5.00 EUR
  events     PaymentCaptured, PaymentRefunded
  delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
  delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
  delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
```

The refund is a second ledger row, `refund refunded 5.00`, written by aFina's ledger consumer
when `PaymentRefunded` arrives. *outstanding* is sCommerce's own balance: the order total less captured
minus refunded, so after a refund the refunded amount counts as due again. The site asks the reader only for
what was never paid (total less captured): the order block (account, thank-you) says *Refunded
5.00 €*, and the pay page offers no payment.

## 3. Who may refund

The Administrator role holds `scommerce_payment_refund` and `afina_refund`; the role
*Membership manager* holds neither, and on this stand cannot open the *Commerce* module at all
(*You don't have enough privileges for this action!*).
`bin/demo.sh verify` checks both:

```text
  ok    refund: LENS-1004 5.00 EUR (RAW-STREET-01), test order, paid by card, captured 5.00, refunded 5.00, 0 gift card(s), 3 deliveries succeeded
  ok    LENS-1004: refund 5.00 EUR re_local_99ccf2452eba1b26e07da250: aFina confirmed, Refunds API of the Stripe mock succeeded, sCommerce ledger stripe-test refunded 5.00
  ok    LENS-1004: 1 refund form posted twice, 1 aFina refund(s), 1 at the Stripe mock; refunded 5.00 of 5.00 EUR; PaymentRefunded published
  ok    roles: Administrator afina_refund, scommerce_payment_refund; Membership manager no refund permission
```

## What to check

- One click, one refund: aFina, the Stripe mock's Refunds API and the sCommerce ledger list the
  same refund once.
- A partial refund works the same way: `bin/demo.sh refund LENS-1001 2.00`, then
  `bin/demo.sh refund LENS-1001 rest` for the 7.00 EUR left; each is its own ledger row.
- The withdrawal right of digital content (waiving it at checkout) comes with a later slice; this
  scenario is the refund mechanics only.

## Downloads and courses are taken back

The refund (here the full amount, from the order screen) reaches aPaywall as `PaymentRefunded`: the order's
rights are revoked. The signed link of the order's download now answers **403** and the account no
longer lists it; the buyer of a course ([scenario 13](13-course-bought-once.md)) leaves its user group
and the lessons answer **401** again. A rights change of another order for the same product stays.
`bin/demo.sh e2e` places a pack order and a course order, refunds both and checks this.
