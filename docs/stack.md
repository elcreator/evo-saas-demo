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
  `EvolutionCMS\Support\DocumentPrivacy` (3.5.9+) recomputes the flag from the groups; the seed
  calls `DocumentPrivacy::refreshAll(DocumentPrivacy::WEB)` after it writes them, as the access
  screen of the manager does.
- **401 and `unauthorized_page`.** A visitor without access to a private document gets HTTP 401
  and the page set as `unauthorized_page` (here *Members only*); `$_REQUEST['refurl']` holds the id
  of the refused page, which the upsell page uses.
- **Session groups.** The document groups of a reader are read into the session at sign-in only.
  A group change takes effect on members-only pages after the next sign-in.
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

## The stand package (`docker/evo/demo-package`)

Not a product: the glue of this stand only.

- `Tiers`: prices, VAT, the EVO groups of each tier, their document groups and the ad rule.
- `Membership`: the reader's tier from their groups, read from the database on every call.
- `AdSlot` and the snippet `saasAdSlot`: house ads for visitors and Free readers.
- `SignupConfirmation`: the confirmation mail of a Free sign-up and its `/saas/confirm` link.
- `Site`: plain arrays for the templates; nothing in it depends on the reader, so cacheable pages
  may use it.

`Membership` and `AdSlot` are temporary: the aPaywall package takes them over in a later slice.
