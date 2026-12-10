# Scenario 16: A gift card for one-off purchases

A reader buys a 25 EUR gift card by card. Its code is issued once the order is paid, mailed, and
shown on the thank-you page and in the account. She then pays a preset pack with the code. A gift
card pays store products only: tiers are subscriptions and never store products, so there is
nothing a gift card could pay them with.

Packages: aVoucher (gift card product, code, mail, `[!aVoucherCodes!]`, `[!aVoucherGiftCard!]`,
payment method **Gift card**), aFina (the delivery that issues the card), sCommerce, Mailpit.

Output recorded on a live stand (`bin/demo.sh up`); URLs are shown with the default ports. Passwords
come from `bin/demo.sh credentials`. Ids, session ids, payment UUIDs and codes differ on every stand.
Codes are masked as `TEST-****-****-XXXX-XXXX`. The seed already went through this once:
`LENS-1002` bought the card, `LENS-1003` paid a pack with it, recorded below.

## 1. Buy the gift card

Signed in as `jana.test@example.test`, add **Gift card 25 EUR** to the cart and pay by card as in
[scenario 11](11-one-off-pack-purchase.md):

(`bin/demo.sh order --items GIFT-25:1` from the command line):

```text
-- Demo order: gift
  store: order LENS-1002 placed (test, 25.00 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8634/pay/cs_test_Rq01xIz1dOFchL8
  Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
  Stripe mock: paid, the reader returns to http://localhost:8631/thank-you/?order=KTjg9TXibneF...
  store: thank-you page shows 1 gift card code(s): TEST-****-****-TAKQ-4ACX
== Order LENS-1002 (#2, test): 25.00 EUR, jana.test@example.test, GIFT-25 x1
  aFina      payment b0582610-9ee2-4a43-956a-d127d3578f4e card captured 25.00 EUR
  ledger     stripe-test final captured 25.00; captured 25.00, outstanding 0.00 EUR
  aVoucher   1 gift card(s) issued
  events     PaymentCaptured
  delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
  delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
```

The thank-you page shows *Your gift cards* with the code, *Value: 25.00 EUR* and *Test card: not
valid for real purchases*, above the order. It shows the code only to the browser session that
placed the order (aVoucher's `[!aVoucherCodes!]`, uncached).

## 2. The code in Mailpit and in the account

Open <http://localhost:8635/>. The newest message is from `hello@framelight.example.test` to
`jana.test@example.test`, subject **Your gift card from Frame & Light**:

```text
Thank you for your order. Here are your gift cards:

*TEST-****-****-TAKQ-4ACX* 25.00 EUR Test card: not valid for real purchases

You can also view your gift cards online for 30 days: Show my gift cards ( http://localhost:8631/avoucher/codes/<token> )

Keep this email: the code is all you need to pay with the card.

Frame & Light
```

<http://localhost:8631/account/> lists the card under *Your gift cards* with its balance.

## 3. Pay a pack with it

Add **Film mono presets** (9.00) to the cart. At checkout, enter the code in the **Gift card
code** field and **Apply**: the box says *Gift card \*\*\*\*-4ACX: up to 25.00 EUR*. Choose the
payment method **Gift card** and **Place order**. The card covers the order, so no Stripe page
opens; the browser goes straight to *Thank you, your order is paid*. With an order above the
balance, the rest is paid by card from the order's pay page. The pay page of an order that still
owes something also has aVoucher's **Gift card** form: enter a code there to pay what is due with it.

`bin/demo.sh order --items PACK-FILM-MONO:1 --giftcard latest` does the same with the newest code
mailed to the reader:

```text
-- Demo order: redeem
  store: gift card TEST-****-****-TAKQ-4ACX -> HTTP 200 The gift card has been added.
  store: order LENS-1003 placed (test, 9.00 EUR): checkout answered success - sCommerce::order.success
== Order LENS-1003 (#3, test): 9.00 EUR, jana.test@example.test, PACK-FILM-MONO x1
  aFina      payment 3512ea45-6ff5-424e-a800-76a51dfacaa8 giftcard captured 9.00 EUR
  ledger     giftcard-test final captured 9.00; captured 9.00, outstanding 0.00 EUR
  events     PaymentCaptured
  delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
  delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
```

The gift card payment is an aFina payment like the card one (provider `giftcard-test` in the
ledger). The account now shows the card with a balance of 16.00 EUR.

## 4. Not for subscriptions

The pricing page says so, and `bin/demo.sh verify` checks it:

```text
  ok    gift: LENS-1002 25.00 EUR (GIFT-25), test order, paid by card, captured 25.00, refunded 0.00, 1 gift card(s), 2 deliveries succeeded
  ok    redeem: LENS-1003 9.00 EUR (PACK-FILM-MONO), test order, paid by giftcard, captured 9.00, refunded 0.00, 0 gift card(s), 2 deliveries succeeded
  ok    Mailpit: 1 gift card code(s) mailed to jana.test@example.test (TEST-****-****-TAKQ-4ACX)
  ok    store: 5 Virtual products (PACK-GOLDEN-HOUR, PACK-FILM-MONO, RAW-STREET-01, COURSE-NIGHT, GIFT-25); no tier or subscription is a store product, so no gift card can pay one
```

## What to check

- The code appears on the thank-you page, in Mailpit and in the account, and only after payment.
- The pack order is paid with no card payment; the card's balance goes down by 9.00.
- No tier can be put into the cart.
