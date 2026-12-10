# Scenario 13: A course bought once, by a Free reader

`COURSE-NIGHT` (Night photography) costs 29.00 EUR. A Free reader who buys it reads the three
lessons of that course for good; the lessons of the other course stay closed, and no tier changes.
A refund of the order closes the course again ([scenario 14](14-refund-one-off-order.md)).

Packages: sCommerce (Virtual product, order), aFina and aFinaStripe (the card payment and its
events), aPaywall (`products`: `COURSE-NIGHT` has a `group`; `orders.environments` holds `live`
and `test`, because the stand's readers pay on the Stripe mock as test orders), the stand package.

Passwords come from `bin/demo.sh credentials`. Output differs per stand (order numbers).

## 1. Before

Sign in as `jana.test@example.test` (Free). Both lessons answer **401** with the upsell page:

```text
GET /courses/night-photography/long-exposures-after-dark/   HTTP 401
GET /courses/portraits/window-light-portraits/              HTTP 401
```

## 2. Buy the course

Open <http://localhost:8631/courses/night-photography/>, **Buy this course**, add it to the cart
and check out. The checkout shows the waiver of the right of withdrawal for digital content (aPaywall);
tick it, choose **Card**, **Place order**, **Pay** on the Stripe Checkout mock.
`bin/demo.sh order --items COURSE-NIGHT:1` does the same through the storefront.

## 3. After

When the payment is captured, aPaywall's consumer of the order events reads the paid order and adds Jana
to the user group *Course: Night photography*, which reads only that course's lessons. Her next
request sees it, without signing in again:

```text
GET /courses/night-photography/long-exposures-after-dark/   HTTP 200
GET /courses/portraits/window-light-portraits/              HTTP 401
```

Jana's tier is still Free: ads stay, the Critiques and Techniques articles show their teaser.

`bin/demo.sh e2e` runs scenarios 11, 13 and 14 against the running stand and refunds the course order at
the end, so `bin/demo.sh verify` still sees the course closed for Jana.
