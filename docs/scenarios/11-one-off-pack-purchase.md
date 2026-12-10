# Scenario 11: A preset pack bought once, by card

A signed-in reader buys a preset pack in the store and pays by card on Stripe Checkout. The order,
its payment and what is still due live in sCommerce's payments ledger; aFina moves the payment
there.

Packages: sCommerce (Virtual product, cart, checkout, orders, payments ledger), aFina and
aFinaStripe (card payment method, Stripe Checkout in `mode=payment`, signed webhook), the Stripe
Checkout mock with stripe-mock, the stand package (`Catalogue`, `Store`, `TestUsers`).

Output recorded on a live stand (`bin/demo.sh up`); URLs are shown with the default ports. Passwords
come from `bin/demo.sh credentials`. Ids, session ids, payment UUIDs and codes differ on every stand.
The seed already went through this once: `LENS-1001`, recorded below.

## 1. The store

Open <http://localhost:8631/store/>. Five products, prices in EUR with 23 % VAT included:

```text
Preset pack       Golden hour presets                   9.00 €
Preset pack       Film mono presets                     9.00 €
RAW practice set  Street, set 1 (RAW practice files)    5.00 €
Video course      Night photography (course for life)  29.00 €
Gift card         Gift card 25 EUR                     25.00 €
```

A visitor sees **Sign in to buy** on a product page: the stand takes test payments from its demo
readers only. Silver and Gold are not in the store: they are subscriptions.

## 2. Add to cart and check out

Sign in as `jana.test@example.test` and open
<http://localhost:8631/store/pack-golden-hour/>. **Add to cart** posts to
`/scommerce/add-to-cart`; the cart count in the header goes to 1.

**Checkout** (<http://localhost:8631/checkout/>) says *Test mode*: Jana is a demo reader, so the
stand answers *test* to `sCommerce.ResolveCheckoutContext` and her order goes to aFina's Stripe
test connection. There is no address: the pack is a Virtual product. Choose **Card** and
**Place order**.

## 3. Pay on Stripe Checkout

The browser lands on the Checkout mock, `http://localhost:8634/pay/cs_test_<...>`, with the
amount and card 4242. **Pay** completes the session and posts a signed
`checkout.session.completed` to aFina's webhook. The browser returns to
`http://localhost:8631/thank-you/?order=<identifier>`: *Thank you, your order is paid*, with the
line and the payment from the ledger. When the browser is back before the webhook or before the
store's ledger has the payment, the page says *Thank you, your payment is being processed* and
reloads itself every few seconds; it offers no second payment while a payment of the order is on
its way (an aFina payment not final yet, or a delivery of its capture still pending). A captured
payment the store's ledger never booked (its delivery is dead) says *Thank you, your payment was
received*: the shop checks it, and neither page offers another payment. A payment still open at
Stripe after two minutes (or a checkout the reader cancelled) stops the reloading and asks to check
back later: another payment is offered only once aFina has it as failed (or expired).

The seed placed `LENS-1001` the same way, through the site like a browser;
`bin/demo.sh order --items PACK-GOLDEN-HOUR:1` places another one:

```text
-- Demo order: pack
  store: order LENS-1001 placed (test, 9.00 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8634/pay/cs_test_Rq01tTrbL7uenIV
  Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
  Stripe mock: paid, the reader returns to http://localhost:8631/thank-you/?order=IeSpGEJN4wbs...
== Order LENS-1001 (#1, test): 9.00 EUR, jana.test@example.test, PACK-GOLDEN-HOUR x1
  aFina      payment 2117c8c5-ef96-4530-a86b-30d0abd23526 card captured 9.00 EUR
  ledger     stripe-test final captured 9.00; captured 9.00, outstanding 0.00 EUR
  events     PaymentCaptured
  delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
  delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
```

`final captured` is the ledger row sCommerce writes for the card capture. aVoucher's consumer
receives every `PaymentCaptured` too; for an order without a gift card it has nothing to issue.
`bin/demo.sh status LENS-1001` prints the same block at any time.

## 4. In the account and in the manager

<http://localhost:8631/account/> lists Jana's orders with their payments. In the EVO manager
(`admin`), *Commerce*, the order shows the same ledger row; that row carries **Refund**
([scenario 14](14-refund-one-off-order.md)).

## What to check

- The checkout asks for no address and says *Test mode* for a demo reader.
- After **Pay**, the thank-you page says the order is paid, and `bin/demo.sh status LENS-1001`
  shows captured = total, outstanding 0.00. `bin/demo.sh verify`:
  `ok    pack: LENS-1001 9.00 EUR (PACK-GOLDEN-HOUR), test order, paid by card, captured 9.00, refunded 0.00, 0 gift card(s), 2 deliveries succeeded`.
- The course page <http://localhost:8631/courses/night-photography/> offers the course on its own
  (`COURSE-NIGHT`, 29.00); opening its lessons after such a purchase comes with a later slice.

## 5. The download

A pack grants a file: aPaywall's `products` list `PACK-GOLDEN-HOUR` with the zip
`packs/golden-hour.zip` in the download store (`core/storage/app/paywall`, written by the seed). When
the payment is captured, the paid order grants the right, and `[!aPaywallDownloads? &order=...!]`
on the thank-you page shows **Your downloads** with a signed link (valid 30 minutes), also in
<http://localhost:8631/account/>. The link needs the same signed-in reader: for another reader or a visitor it
answers **403**. Because the stand's readers pay as test orders, `orders.environments` is `['live', 'test']`.
The checkout asks for the waiver of the right of withdrawal before an order with digital content.
