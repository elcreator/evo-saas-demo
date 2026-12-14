# evo-saas-demo

```bash
git clone https://github.com/elcreator/evo-saas-demo.git
cd evo-saas-demo
bin/demo.sh up
```

[![stand](https://github.com/elcreator/evo-saas-demo/actions/workflows/stand.yml/badge.svg)](https://github.com/elcreator/evo-saas-demo/actions/workflows/stand.yml)

`bin/demo.sh up` checks Docker, the ports and the disk, writes `.env` and per-stand secrets,
builds the images from the package commits pinned in
[docker/evo/sources.lock](docker/evo/sources.lock), starts everything, seeds the site, runs
`verify` and prints every URL and sign-in. The first run builds the images and takes a while;
run it again at any time, it only does what is missing. `bin/demo.sh reset` starts over from scratch.

## What to open

| | |
|---|---|
| Site | <http://localhost:8631/>: read as a visitor, then sign in as `jana.test@example.test` (Free), `silvia.test@example.test` (Silver) or `gustav.test@example.test` (Gold); passwords are printed by `up` |
| Tiers and prices | <http://localhost:8631/pricing/> |
| Free sign-up | <http://localhost:8631/register/>: the confirmation mail arrives in Mailpit |
| Store | <http://localhost:8631/store/>: preset packs, a RAW set, a course and a gift card, bought once; a demo reader pays a test order on the Stripe Checkout mock |
| Stripe Checkout mock | <http://localhost:8634/>: the card page the store sends the reader to |
| Stripe Billing mock | <http://localhost:8634/subscriptions>: subscriptions and their clock (**Advance period**, **Retry**, **Cancel at period end**) |
| EVO manager | <http://localhost:8631/manager/>: `admin`, or `manager` (role Membership manager) |
| Mailpit | <http://localhost:8635/>: confirmation and password reset mails, gift card codes |
| MCP Inspector | <http://localhost:8636/> (link with token printed by `up`): the site's MCP tools as an AI agent sees them |
| Terminal | <http://localhost:8631/term/> |

`bin/demo.sh credentials` prints the sign-ins again; [Scenarios](#scenarios) has the walkthroughs.

## Requirements

- Docker with Compose v2, and at least 4 GB of free disk for the first build (`up` checks it). On Windows, run
  `bin/demo.sh` from Git Bash; it calls `docker.exe`.
- The ports 8631 and 8634-8637 free on 127.0.0.1 (other ports: set `DEMO_*_PORT` in `.env`).
- Network access during the build (GitHub, Packagist, Docker Hub). No token: every package of this stand is public.

## The stack in short

Each package below is described in [docs/stack.md](docs/stack.md): what its main branch does today
and where the stand shows it.

- **Site:** Evolution CMS 3.5 (user and document groups, `privateweb`, the page cache), aLatteX
  (Latte templates), aSocialAuth (sign-in and Free sign-up).
- **Paywall:** aPaywall (levels on the EVO groups, the teaser, the upsell page, house ads, cache-safe output, a
  level change without a new sign-in).
- **Store:** sCommerce (catalogue, cart, checkout, orders and their payments ledger), aFina with
  aFinaStripe (card payments and refunds on a local Stripe mock), aVoucher (gift cards).
- **AI:** eMCP (MCP endpoint), with the official MCP Inspector as the client.

## About

A runnable demo of a membership site on Evolution CMS: **Frame & Light**, a photography school with
free articles, members-only critiques and techniques, and Gold video courses. Tiers are aPaywall
levels on plain EVO user groups; members' articles show a teaser below Silver, Gold lessons are
private documents, and ads show only to visitors and Free readers. Everything runs locally in
Docker, with no hosted service in between.

The stand grows in slices and uses only what the packages can do today. Tiers have no payment yet:
a tier is given by the membership manager (or `bin/demo.sh tier`), and the reader's next page view
sees it, without signing in again. One-off purchases are here: a store with preset packs, a RAW set,
a course and gift cards, paid by card on a local Stripe mock or with a gift card, refunded from the
order screen. A pack or a RAW set pays out a download link, a course bought on its own opens its lessons, and a refund takes both back (`bin/demo.sh e2e`). The site does not sell subscriptions yet; the
Stripe mock already bills them, with a clock to move them through renewals, and `bin/demo.sh billing` drives it
through aFina and aFinaStripe the way the site will.

## Tiers

Prices in EUR, VAT 23 % included (the Slovak standard rate); a year costs ten months. The levels
themselves are configuration, not code: aPaywall's `levels` in
[docker/evo/aPaywall.php](docker/evo/aPaywall.php) (codes, labels, ranks and EVO user groups; Free,
Silver and Gold are only this stand's data). Prices, benefits and the document groups each level
opens are in `docker/evo/demo-package/src/Tiers.php`.

| | Free | Silver | Gold |
|---|---|---|---|
| A month | 0 | 6.90 | 14.90 |
| A year | 0 | 69.00 | 149.00 |
| Basics (free articles) | yes | yes | yes |
| Critiques and Techniques | the first paragraph and "Upgrade to Silver" | yes | yes |
| Course pages (description, syllabus) | yes | yes | yes |
| Course lessons | locked (401, upsell page) | locked (401, upsell page) | yes |
| House ads (3 slots: top, inside the article, sidebar) | shown | none | none |

Any paid tier removes every ad (`ads.hide_from = silver` in `docker/evo/aPaywall.php`). The buttons
on the pricing page say "Coming soon".

How a tier is built from what the core has:

| Level | EVO user group | reads the EVO document groups (web) |
|---|---|---|
| Free | none: visitors and readers without a level group | none |
| Silver | `Silver members` | none: the articles are public, aPaywall shows the teaser |
| Gold | `Gold members` | `Course: Night photography`, `Course: Portraits` (the lessons; course pages stay public) |

Every article, course and lesson has aPaywall's TV `access_level` (`free`, `silver`, `gold`). An
article template prints its text only through `[!aPaywallContent!]`: below the article's level the
reader gets the first paragraph and the upgrade block, and the rest of the text is not in the HTML.
The core marks the lessons `privateweb`; a reader without access gets **401** and the
`unauthorized_page`, here the **Members only** page, where `[!aPaywallUpsell!]` names the lesson,
the level it needs and, for a visitor, a sign-in link back to it.

## Packages and what they do here

| Package | Used for |
|---|---|
| [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5 on PHP 8.4, MariaDB | the site and its manager; user and document groups as tiers, `privateweb`, 401 and `unauthorized_page`, the page cache |
| aLatteX | every template is Latte (`docker/site/views/`); `{evoUncachedSnippet()}` for everything that depends on the reader |
| [aPaywall](https://github.com/elcreator/aPaywall) | levels Free < Silver < Gold on the EVO user groups, the article teaser (`aPaywallContent`), the upsell page (`aPaywallUpsell`), the house ads (`aPaywallAds`), `Cache-Control: private` and the level in the page cache key, the session's groups refreshed on every request |
| aSocialAuth | sign-in with e-mail and password, Free sign-up, password reset; the Google button sends the browser to Google with a placeholder client id, where Google refuses the unknown client |
| eMCP | MCP endpoint `/mcp/content` for AI agents, with its `evo.*` content tools |
| [sCommerce](https://github.com/Seiger/sCommerce) 1.4 (with sGallery) | the store: Virtual products (no delivery, no stock), cart, checkout, orders `LENS-1001`..., the order's payments ledger, the order screen with **Refund** |
| [aFina](https://github.com/elcreator/aFina) | payments for sCommerce: the card payment method, payments, refunds and their events, deliveries to the sCommerce ledger and to aVoucher |
| [aFinaStripe](https://github.com/elcreator/aFinaStripe) | Stripe Checkout (`mode=payment`) and refunds, signed webhooks; Stripe Billing (Checkout `mode=subscription`, upgrade now, downgrade at the period end, cancel and resume), so far driven by `bin/demo.sh billing`; here against the local mock |
| [aVoucher](https://github.com/elcreator/aVoucher) | gift cards: `GIFT-25` issues a code once paid, mails it, shows it on the thank-you page and in the account, and pays later orders as a payment method |
| `evo-saas-demo/stand` (`docker/evo/demo-package`) | the stand's own glue: prices and benefits per level, the document groups each level opens, the sign-up confirmation mail, helpers for the templates, the store's catalogue, test orders for the demo readers |

## Services and ports

All ports are bound to 127.0.0.1. `bin/demo.sh up` refuses to start when one of them is taken.

| Port | Service |
|---|---|
| 8631 | the site: pages, EVO manager, terminal at `/term/`, eMCP at `/mcp/content` |
| 8632, 8633 | reserved for later slices |
| 8634 | Stripe Checkout and Billing mock: the card page, the Subscriptions page, in front of stripe-mock (`/v1`) |
| 8635 | Mailpit: every mail the site sends |
| 8636, 8637 | MCP Inspector (official web UI) and its proxy |
| 8638 | reserved (S3 storage for downloads) |

## Commands

```bash
bin/demo.sh up            # the whole stand; idempotent
bin/demo.sh credentials   # every URL, sign-in and token of this stand
bin/demo.sh verify        # URLs, paywall and ads per tier, page cache, no external hosts, MCP tools, store orders
bin/demo.sh tier jana.test@example.test silver   # give a reader a tier (free, silver, gold)
bin/demo.sh order --items PACK-GOLDEN-HOUR:1     # a store order as Jana, paid by card on the Stripe mock
bin/demo.sh order --items PACK-FILM-MONO:1 --giftcard latest   # paid with Jana's latest mailed gift card
bin/demo.sh status LENS-1001                     # payments, ledger, refunds, gift cards of an order
bin/demo.sh refund LENS-1001 2.00                # the admin refunds 2.00 EUR on the order screen (rest: all that is left)
bin/demo.sh billing                              # a test subscription through aFina and the Billing mock: subscribe, upgrade, downgrade, renew, cancel
bin/demo.sh subscribe price_gold_monthly         # a test subscription Checkout through aFina: open the printed pay page, press Subscribe
bin/demo.sh clock sub_local_... advance_fail     # a button of the Subscriptions page (advance_paid, retry_paid, retry_fail, ...)
bin/demo.sh reset         # delete the stand's data and secrets, then up again
bin/demo.sh help          # everything else (seed, pin, down, destroy, compose ...)
```

## URLs and sign-ins

Passwords and tokens are generated per stand into `secrets/` (gitignored; a second stand gets
`secrets/projects/<project>/`); `bin/demo.sh credentials` prints them all.

| | URL | Sign in |
|---|---|---|
| Site, Free reader | <http://localhost:8631/login/> | `jana.test@example.test` / `secrets/jana_password` |
| Site, Silver reader | same | `silvia.test@example.test` / `secrets/silvia_password` |
| Site, Gold reader | same | `gustav.test@example.test` / `secrets/gustav_password` |
| EVO manager | <http://localhost:8631/manager/> | `admin` / `secrets/evo_admin_password` |
| EVO manager, membership manager | same | `manager` / `secrets/manager_password` (role **Membership manager**) |
| Terminal (ttyd, in `core/`) | <http://localhost:8631/term/> | `term` / `secrets/term_password` |
| Mailpit | <http://localhost:8635/> | none |
| MCP Inspector | `http://localhost:8636/?MCP_INSPECTOR_API_TOKEN=<secrets/inspector_token>` | servers `evo-saas-manager`, `evo-saas-admin` are preconfigured |

**Users.** `admin` is the EVO administrator. `manager` has the role *Membership manager*:
documents, users and their groups, document access and the cache; no templates, code, roles or
system settings. The three readers have role 0 and differ only by their group.

**eMCP tokens.** The seed issues two personal access tokens: `admin` (scopes `mcp:read mcp:call
mcp:write`) and `manager` (`mcp:read mcp:call`). The Inspector's catalogue holds both.

## The site

| Page | URL |
|---|---|
| Home | <http://localhost:8631/> |
| Sections | `/basics/`, `/critiques/`, `/techniques/`, `/courses/` |
| Free article (cacheable) | <http://localhost:8631/basics/light-and-exposure/> |
| Silver article | <http://localhost:8631/critiques/a-street-portrait-at-dusk/> |
| Course page (public) | <http://localhost:8631/courses/night-photography/> |
| Gold lesson | <http://localhost:8631/courses/night-photography/long-exposures-after-dark/> |
| Tiers and prices | <http://localhost:8631/pricing/> |
| Sign in, Free sign-up, new password | `/login/`, `/register/`, `/reset-password/` |
| Account: tier, gift cards, orders | <http://localhost:8631/account/> |
| Store and a product | <http://localhost:8631/store/>, <http://localhost:8631/store/pack-golden-hour/> |
| Cart, checkout, thank-you, pay page | `/cart/`, `/checkout/`, `/thank-you/`, `/pay/?order=<identifier>` |

The store sells, in EUR with 23 % VAT included (`docker/evo/demo-package/src/Catalogue.php`):

| SKU | Product | Price |
|---|---|---|
| `PACK-GOLDEN-HOUR` | Golden hour presets (pack) | 9.00 |
| `PACK-FILM-MONO` | Film mono presets (pack) | 9.00 |
| `RAW-STREET-01` | Street at night, RAW set | 5.00 |
| `COURSE-NIGHT` | Night photography, the course on its own | 29.00 |
| `GIFT-25` | Gift card, 25 EUR | 25.00 |

Tiers are not store products: they are not sold through the cart, and a gift card cannot pay
them. The course page of Night photography links to `COURSE-NIGHT`.

Listings show every article with its tier badge, the locked ones included: title and intro only,
never the text, and the same for every reader. The account page shows the reader's level and what it
opens.

## What the seed creates

`bin/demo.sh seed` is idempotent (everything is found by alias, name or e-mail); `up` runs it.

| | |
|---|---|
| Templates | `site-home`, `site-section`, `site-article`, `site-course`, `site-lesson`, `site-pricing`, `site-login`, `site-account`, `site-members-only`, `site-page`, `site-store`, `site-cart`, `site-checkout`, `site-thank-you`, `site-pay`, `s_commerce_product` (Latte; layout `site-base.latte`) |
| Content | Basics: 4 free articles (cacheable); Critiques and Techniques: 3 articles each (Silver); Courses: Night photography and Portraits, 3 lessons each (Gold) |
| Pictures | cover pictures drawn by the seed with PHP GD, SVG house ads and posters; no third-party images |
| TV | aPaywall's `access_level` (options from the levels: `free`, `silver`, `gold`) on articles, courses and lessons |
| Groups | user groups `Silver members`, `Gold members` (from the levels); document groups `Course: Night photography`, `Course: Portraits`; web access as in [Tiers](#tiers); `privateweb` recomputed |
| Settings | site name Frame & Light, friendly URLs, chunk processor aLatteX, page cache on, `unauthorized_page` = Members only, mail to Mailpit from `hello@framelight.example.test` |
| Users | `admin`, `manager` (Membership manager), Jana (Free), Silvia (Silver), Gustav (Gold) |
| MCP | eMCP tokens for `admin` and `manager`, and the Inspector catalogue |
| Store | the page Store (the products' category), the cart, checkout, thank-you and pay pages, five Virtual sCommerce products with pictures drawn by the seed |
| Payments | aFina Stripe connections (test, and live with a fake key), payment methods **Card** and **Gift card**, refund permissions for the Administrator role |
| Demo orders | `LENS-1001` a pack by card; `LENS-1002` a gift card by card, its code mailed; `LENS-1003` a pack paid with that code; `LENS-1004` (Silvia) a RAW set refunded in full by the admin |

## Scenarios

| # | Scenario |
|---|---|
| 1 | [Free sign-up](docs/scenarios/01-free-signup.md) |
| 2 | [Ads for Free readers only, and the page cache](docs/scenarios/02-ads-for-free-only.md) |
| 3 | [A Gold course under lock, and a tier change](docs/scenarios/03-gold-course-locked.md) |
| 4 | [An article: the teaser, then the full text](docs/scenarios/04-article-teaser.md) |
| 11 | [A preset pack bought once, by card](docs/scenarios/11-one-off-pack-purchase.md) |
| 13 | [A course bought once, by a Free reader](docs/scenarios/13-course-bought-once.md) |
| 14 | [A one-off order refunded from the order screen](docs/scenarios/14-refund-one-off-order.md) |
| 16 | [A gift card for one-off purchases](docs/scenarios/16-gift-card-for-one-off-purchases.md) |

Numbers follow the stand's plan; the missing ones come with later slices.

What `bin/demo.sh verify` checks, and what to check by hand:

- a visitor gets a free article with 3 ad slots (`data-ad-slot`), the first paragraph of a
  Critiques article with "Upgrade to Silver" and a sign-in link (the rest of the text is not in the
  HTML), and **401** with the Members only page and "Upgrade to Gold" on a lesson;
- Jana (Free) sees the ads, the teaser and the 401; Silvia (Silver) gets **no ad markup** in the
  HTML, the full Critiques article, the lesson 401; Gustav (Gold) gets no ads and the lesson;
- `bin/demo.sh tier` moves Jana to Silver, Gold and back to Free while she stays signed in: the same
  session gets the full article, then the lesson, then the teaser again, each on the next request;
- the free article comes from the core's page cache; visitor -> Gold -> visitor gives 3/0/3 ad
  slots, the two visitor responses are identical, and the Gold response differs only by the ad slots
  and the header's account links; the article answers `Cache-Control: private` and `Vary: Cookie`;
  after a cache clear Gold first, then a visitor: 3 slots and no trace of Gustav;
- no page links or loads anything from another host (the Google button is the site's own
  `/asocialauth/google`);
- the MCP Inspector lists the `evo.*` tools for both tokens; `/mcp/content` without a token is 401;
- the store pages answer, the course page offers `COURSE-NIGHT`, the Stripe Checkout mock is up, its
  Subscriptions page answers and its prices are in EUR;
- each demo order is a test order, fully captured in the sCommerce ledger, paid by the expected
  method, with every aFina delivery succeeded; the refunded order has one refund, the same at aFina,
  at the Stripe mock and in the ledger, although the form was posted twice; only the Administrator
  holds the refund permissions;
- Mailpit holds Jana's gift card code; every store product is Virtual and none is a tier.

## Mocks

| Real thing | On the stand |
|---|---|
| Mail | Mailpit |
| Ads | house ads: local SVG pictures linking to the site's own pages; no ad network, script, tracking or request to another host |
| Lesson videos | a local SVG poster and the lesson text; no external player |
| Google sign-in | placeholder OAuth keys: the button reaches Google's authorization endpoint, which refuses the unknown client |
| Stripe | [stripe-mock](https://github.com/stripe/stripe-mock) for the API, and a small Checkout page in front of it (`docker/stripe-checkout`): **Pay** completes the session and posts a signed `checkout.session.completed` to aFina; refunds post signed `refund.*` webhooks. The keys are generated fakes (`sk_test_demo...`, `whsec_demo...`) |
| Card | the Checkout mock's page shows card 4242; nothing is charged. **Subscribe** also offers 4000 0000 0000 0341: it attaches and pays the first invoice, its later charges are declined |
| Stripe Billing | the same mock keeps subscriptions, schedules, invoices and their payments, which stripe-mock has no state for; see below. The tier buttons on the pricing page still say "Coming soon" |

### Stripe Billing mock

`docker/stripe-checkout/billing.php` answers the Billing calls aFinaStripe makes; stripe-mock first checks
the parameters of every write (names, types and enum values) and its 400 is the answer.

- **Prices** (`prices.json`, EUR, VAT included): `price_silver_monthly` 6.90, `price_silver_yearly` 69.00,
  `price_gold_monthly` 14.90, `price_gold_yearly` 149.00 (lookup keys `silver-monthly` ...).
- **Checkout `mode=subscription`**: **Subscribe** on `/pay/<session>` starts the subscription with its first
  invoice paid, by card 4242 or 4000 0000 0000 0341 (an upgrade on the latter is declined), and posts `customer.subscription.created`, `invoice.paid`, `checkout.session.completed`.
  `POST /v1/checkout/sessions/<id>/expire` closes an open session (`checkout.session.expired`).
- **Changes**: `POST /v1/subscriptions/<id>` with `proration_behavior=always_invoice` invoices the
  prorated difference at once; with `payment_behavior=pending_if_incomplete` a declined charge leaves the
  old price and a `pending_update` until the invoice is paid. A downgrade is a subscription schedule
  (`from_subscription`, phases, release); `cancel_at_period_end`, `cancel_at`, `DELETE` (cancel now).
- **The clock** (`/subscriptions`, or `bin/demo.sh clock`): each subscription runs on its own clock, as
  with Stripe test clocks. **Advance period: paid / fail** ends the period: a subscription set to cancel
  ends, otherwise the next period starts (at a scheduled price, if any) and its invoice is paid or declined
  (`past_due`); the button decides, and puts the matching card on file. **Retry: paid / fail** tries the open invoices again; after the 4th declined attempt of a
  renewal Stripe gives up and cancels. Periods may lie in the future; event and payment times are the
  wall clock.
- **Webhooks** of a subscription go out in order; one the site does not take holds the rest until
  **Resend webhook**. **Resend the last webhook** posts the same event again (a duplicate).
- `GET /subscriptions/<id>` is the JSON state for scripts; a refund of an invoice's PaymentIntent works
  like one of a session's.

Not modelled: trials, coupons, taxes, quantities other than 1 on the page, invoice items of
`create_prorations`, customers and payment methods as API objects.

## Stand workarounds

These work around gaps outside the stand; each is marked in the code:

- **The sign-up confirmation mail.** aSocialAuth creates password accounts unverified and leaves
  the confirmation mail to the site; the core refuses to sign in an unverified user. The stand
  sends the mail on `OnUserFormSave` with the core's own verification key, and `/saas/confirm`
  checks it (`SignupConfirmation`).
- **The article template is held in the database.** The core never caches a page rendered from a
  file template (it sets `cacheable = 0` for it). To show that the page cache does not mix up
  readers, the seed loads `views/site-article.latte` into the database template `site-article`;
  every other template is a file.
- **The page cache is switched on.** A fresh install has `enable_cache` unset; the seed sets it.
- **Store orders of the demo readers are test orders.** sCommerce asks `sCommerce.ResolveCheckoutContext`
  whether an order is a test; the stand answers *test* for the readers listed in
  `core/custom/config/demoStand.php` (`TestUsers`), so their payments go to aFina's Stripe test
  connection on the mock. Everyone else would pay live, which the stand refuses: its live key is fake.
- **A fake live Stripe connection.** aFina adds sCommerce payment methods from a live connection
  only, so the seed adds one with a key that is never valid; `api.stripe.com` resolves to
  127.0.0.1 inside the containers.
- **Store pages are uncached.** sCommerce's JSON routes need the session's CSRF token; the store
  templates are files (never page-cached) and print it in the head.

## Stop and reset

```bash
bin/demo.sh down          # stop; volumes and secrets stay, `up` resumes
bin/demo.sh destroy       # stop and delete volumes, secrets and seed state; `up` starts fresh
bin/demo.sh reset         # destroy, then up
```

All of them act on the stand's compose project only (`COMPOSE_PROJECT_NAME`, default
`evo-saas-demo`), including its secrets. A second stand on the same machine needs its own project
name and ports, set in the environment or in its `.env`:

```bash
COMPOSE_PROJECT_NAME=evo-saas-demo-2 DEMO_SITE_PORT=8731 DEMO_MAILPIT_PORT=8735 \
DEMO_INSPECTOR_PORT=8736 DEMO_INSPECTOR_SANDBOX_PORT=8737 bin/demo.sh up
```

## Continuous integration

[.github/workflows/stand.yml](.github/workflows/stand.yml) runs on every push and pull request,
nightly and by hand:

- a fast job: `shellcheck`, the per-project secrets test, `docker compose config`, the links of
  README and docs, `sources.lock` and the stand package's unit tests;
- the Stripe mock's tests: webhook resend, refunds, and Billing (`docker/stripe-checkout/tests/`, PHP
  without Docker);
- the stand job: `bin/demo.sh up` from a clean checkout on `ubuntu-latest` (PACKAGES=github), then
  `bin/demo.sh verify` and `bin/demo.sh billing`. On a failure it uploads the compose logs and the `verify` output as the
  artifact `stand-logs`. No token is needed.

## For package developers

`PACKAGES` in `.env` picks where Evolution CMS and the packages come from:

| `PACKAGES` | Sources |
|---|---|
| `github` (default) | [docker/evo/sources.lock](docker/evo/sources.lock): repository, ref and commit of the CMS tree and of every package. A row whose code is in a Packagist release installs from Packagist; the others are GitHub tarballs of the commit, installed as Composer path packages. |
| `local` | your working copies, as build contexts: `EVO_SRC`, `ALATTEX_SRC`, `ASOCIALAUTH_SRC`, `EMCP_SRC` in `.env` (relative paths) |
| `packagist` | Packagist, with the constraints in `docker/evo/composer.packagist.json` (the CMS tree still from `EVO_SRC`) |

`bin/demo.sh pin` moves `sources.lock` to the current head of every package. Details and the
layout of the repository are in [docs/reuse.md](docs/reuse.md).

## Not real

There are no payments, keys or third-party requests. The readers use `example.test` addresses and
Frame & Light is invented.

## License

[GPL-3.0](LICENSE)
