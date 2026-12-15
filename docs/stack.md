# The stack

What each package of this stand does on its main branch today, and where the stand shows it. Only
what the pinned commits in [docker/evo/sources.lock](../docker/evo/sources.lock) can do is
described here.

## Evolution CMS 3.5

The site and its manager, on PHP 8.4 and MariaDB 10.11.

- **Users and roles.** Readers and managers live in one `users` table. Readers have role 0 (no
  manager access); `manager` has the role *Membership manager* created by the seed.
- **User groups and document groups.** A user group reads a document group through
  `membergroup_access`; context 1 is the web side. The stand's tiers are these groups
  (see [README, Tiers](../README.md#tiers)).
- **`privateweb`.** A document in a document group that a user group reads on the web is private.
  `EvolutionCMS\Support\DocumentPrivacy` (3.5.9+) recomputes the flag from the groups; after it
  writes them, the seed calls `DocumentPrivacy::refresh($id, DocumentPrivacy::WEB)` for each of its
  own documents, so no other document on the site changes its privacy. A re-seed of an older stand
  takes only the seeded articles out of the old `Member articles` group, and removes the group only
  when no other document is left in it.
- **401 and `unauthorized_page`.** A visitor without access to a private document gets HTTP 401
  and the page set as `unauthorized_page` (here *Members only*); `$_REQUEST['refurl']` holds the id
  of the refused page, which the upsell page uses.
- **Session groups.** The core reads the document groups of a reader into the session at sign-in
  only. On its own, a group change would open or close private pages after the next sign-in;
  aPaywall refreshes them on every request (below).
- **Page cache.** With `enable_cache` on, a cacheable document is stored with its template output
  after the first view and served from `core/storage/bootstrap/docid_*.pageCache.php`. Uncached
  snippet tags `[!...!]` in it run on every request. Pages rendered from a file template are never
  cached.

Shown in: [scenario 2](scenarios/02-ads-for-free-only.md) and [scenario 3](scenarios/03-gold-course-locked.md).

## aLatteX

Latte templates for Evolution CMS. Templates are files in `views/` named after the template alias
(source "file", extension `latte`), or Latte held in a database template; layouts and partials
(`{layout 'site-base.latte'}`, `{include 'site-card.latte'}`) resolve under `views/`. Document
fields are Latte variables, `$evo` and `app()` are available, and EVO tags pass through.
`{evoUncachedSnippet('name', [...])}` prints `[!name? ...!]`, which the core runs after Latte on
every request, cached page or not.

Shown in: every page; `docker/site/views/`.

## aPaywall

Access levels on top of the EVO user and document groups (tag 0.1.5).

- **Levels.** Any number, with any codes, ordered by rank in the configuration; each level above
  the lowest is granted by an EVO user group, the lowest is everyone's. The stand's Free, Silver and
  Gold are in `docker/evo/aPaywall.php`; `php artisan apaywall:check` validates them against the EVO
  groups (the seed's `verify` runs it), and the seed creates the `access_level` TV from them as
  `apaywall:tv` does.
- **Session refresh.** On `OnWebPageInit`, before the core checks access to a cached or an uncached
  document, the package recomputes the reader's document groups with the core's sign-in query and
  rewrites the session when they differ. A level change counts on the reader's next request.
- **Teaser.** `[!aPaywallContent!]` prints the document text, or for a reader below the document's
  `access_level` the first paragraph and an upgrade block ("Upgrade to Silver"). The rest of the text
  is never in the HTML.
- **Upsell page.** `[!aPaywallUpsell!]` on the `unauthorized_page` names the refused private
  document, the level it needs, the pricing page and, for a visitor, a sign-in link back to it.
- **House ads.** `[!aPaywallAds? &slot=`top`!]` prints a local picture and link for readers below
  `hide_from` (here Silver), and no markup at all from that level on.
- **Cache safety.** Level-dependent responses get `Cache-Control: private, no-cache` and
  `Vary: Cookie`; with `cache_type = 2` the reader's sign-in state, level and document groups become
  part of the page cache key.
- One-off products, downloads and credits are in the package too; the stand uses them in a later
  slice.

Shown in: [scenario 2](scenarios/02-ads-for-free-only.md), [scenario 3](scenarios/03-gold-course-locked.md)
and [scenario 4](scenarios/04-article-teaser.md).

## aSocialAuth

Sign-in for the front end and the manager through `\UserManager`.

- **E-mail and password.** Sign-in (`login`), sign-up (`register`, off by default; the stand turns
  it on), password reset by mail (`recover`, `reset`, with `credentials.reset_path`). New password
  accounts get role 0, no groups (the Free tier) and `verified = 0`; the confirmation mail is left
  to the site.
- **Providers.** Google and 50+ other networks through HybridAuth. `registration.enable` creates a
  user on a first provider sign-in; it stays off here.
- **Widget.** `[[aSocialAuthLogin? &form=`register`]]`, `[[aSocialAuthCredentials? &form=`reset`]]`:
  plain forms with CSRF tokens; messages after a redirect are flashed into the next widget.

Shown in: [scenario 1](scenarios/01-free-signup.md).

## eMCP

MCP endpoint for AI agents at `/mcp/content`, built on `laravel/mcp`. Personal access tokens carry
scopes (`mcp:read`, `mcp:call`, `mcp:write`) and act with the permissions and document groups of
their user. The content tools are `evo.content.*` (search, get, tree, ancestors, siblings),
`evo.model.*`, `evo.elements.*`, and the write tools `evo.write.*` behind `mcp:write` and the
manager permission of each action. Without a token the endpoint answers 401.

Shown in: `bin/demo.sh verify` (the MCP Inspector lists the tools of both tokens), and the
Inspector at <http://localhost:8636/>.

## sCommerce

The store, with sGallery for its pictures. On this stand:

- **Virtual products** (`mode` 6): no delivery and no stock; `deliveries_on` is off, so the
  checkout asks only for contact data and a payment method. Prices in EUR; order numbers start at
  `LENS-1001`.
- **Routes** the store pages call: `/scommerce/add-to-cart`, `remove-from-cart`, `set-order-data`,
  `process-order`, `pay-order/{method}`. They need the session's CSRF token.
- **Product page**: sCommerce renders every product with the template `s_commerce_product`; here
  it is a Latte file.
- **Payments ledger.** Each order keeps its payments in `s_order_payments` (captures and refunds);
  what is still due is computed from it. The order screen of the manager (*Commerce*, an order)
  lists the ledger and offers **Refund** on a row to a manager with `scommerce_payment_refund`.
- **Test or live.** The event `sCommerce.ResolveCheckoutContext` decides whether an order is a
  test order; the stand answers *test* for its demo readers.

Shown in: [scenario 11](scenarios/11-one-off-pack-purchase.md) and [scenario 14](scenarios/14-refund-one-off-order.md).

## aFina and aFinaStripe

aFina is the payment layer behind sCommerce: provider connections (here Stripe, test and live),
payment methods for the checkout (`afina:scommerce-payment-method`), payments and refunds with
their events (`PaymentCaptured`, `PaymentRefunded`), and deliveries of those events to consumers:
the sCommerce ledger (`afina/scommerce/ledger.v1`) and aVoucher's gift cards. The worker runs
`afina:deliver`. A refund needs `afina_refund` besides sCommerce's permission; a second post of the
same refund form returns the first result instead of refunding again.

aFinaStripe is its Stripe provider: Stripe Checkout in `mode=payment`, refunds through the Refunds
API, and signed webhooks at `/afina/finance/webhooks/<public id>`. Here it talks to the Checkout
mock (`AFINA_STRIPE_API_BASE`), which proxies the API to stripe-mock.

For subscriptions it is aFina's recurring provider (`RecurringPayments`): Checkout in
`mode=subscription`, an upgrade invoiced at once, a downgrade through a subscription schedule, cancel
and resume; every state is read back from Stripe and the subscription and invoice webhooks become
aFina's subscription states and invoice payments. The same mock keeps Stripe Billing for it, with a clock
per subscription (`/subscriptions` on port 8634). `bin/demo.sh billing` runs a test subscription through
all of it; the site's pricing page does not use it yet.

Shown in: [scenario 11](scenarios/11-one-off-pack-purchase.md) and [scenario 14](scenarios/14-refund-one-off-order.md).

## aVoucher

Gift cards. A product whose SKU is listed in `gift_cards.skus` (here `GIFT-25`) issues a code
once its order is paid in full. The code is mailed, shown on the thank-you page to the session that
placed the order (`[!aVoucherCodes!]`) and in the account (`[!aVoucherCodes? &for=`account`!]`).
At checkout `[!aVoucherGiftCard!]` takes a code, and the payment method **Gift card**
(`avoucher:giftcards:payment-method`) pays with it, in full or in part; the balance never goes
below zero. Codes of test orders start with `TEST-`.

Shown in: [scenario 16](scenarios/16-gift-card-for-one-off-purchases.md).

## The stand package (`docker/evo/demo-package`)

Not a product: the glue of this stand only.

- `Tiers`: prices, VAT and benefits per level code, and the document groups each level reads.
- `SignupConfirmation`: the confirmation mail of a Free sign-up and its `/saas/confirm` link.
- `Site`: plain arrays for the templates, with levels and the reader's level from aPaywall; only
  `reader()`, `opens()` and `seesAds()` depend on the reader, and only uncached pages call them.
- The snippet `saasAccountNav`: the header's sign-in links or the reader's name and level, and the
  cart link.
- `Catalogue`: what the store sells (SKU, kind, title, price) and the product of a course; the
  seed creates the sCommerce products from it. Tiers are not in it.
- `Store`: plain arrays of products, the cart, checkout, orders and their ledger for the store
  templates (uncached pages only).
- `TestUsers`: the demo readers whose store orders are test orders (`demoStand.test_users`).
