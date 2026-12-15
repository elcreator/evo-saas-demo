# Reusing this demo

This stand follows the layout and conventions of
[evo-shop-demo](https://github.com/elcreator/evo-shop-demo), whose `docs/reuse.md` explains in
detail how to build another demo from it. This page lists what is particular to evo-saas-demo.

## Layout

| File | Role |
|---|---|
| `compose.yaml` | services, named images, ports, secrets, volumes; profile `tools` for the seed container |
| `.env.example` | package sources and ports; `bin/demo.sh` copies it to `.env` (gitignored) |
| `bin/demo.sh` | the only entry point: secrets, build, start, seed, verify, `tier`, `order`, `status`, `refund`, stop, destroy |
| `bin/tests/demo-secrets-test.sh` | secrets stay per compose project (runs `bin/demo.sh` against a stub docker) |
| `docker/evo/Dockerfile` | EVO 3.5 on PHP 8.4 + Apache; the package sources by `PACKAGES` mode; Composer runs in the image |
| `docker/evo/sources.lock`, `sources.php` | the pinned commits of `PACKAGES=github` and the tool that fetches and re-pins them |
| `docker/evo/composer.*.json` | the packages merged into the EVO core (`core/custom/composer.json`), one file per `PACKAGES` mode |
| `docker/evo/aPaywall.php` | the stand's aPaywall settings: levels, teaser, upsell pages, house ads; the entrypoint copies it into `core/custom` |
| `docker/evo/entrypoint.sh` | installs EVO on first start, writes the DB config and the demo settings (aSocialAuth, aPaywall, aFina, aVoucher, test readers), publishes eMCP's and sCommerce's config, copies the templates, migrates, starts ttyd; roles `web`, `worker`, `seed` |
| `docker/evo/scommerce-settings.php` | sCommerce settings of the stand: EUR, Virtual products, no delivery, order numbers `LENS-1001`... |
| `docker/evo/worker.sh` | aFina deliveries, the CMS task queue and `schedule:run`, every 5 seconds |
| `docker/stripe-checkout/` | the Stripe Checkout mock (from evo-shop-demo): the pay page, refunds and signed webhooks in front of stripe-mock; Stripe Billing (`billing.php`, prices in `prices.json`): subscriptions, schedules, invoices and the Subscriptions page with its clock; tests in `tests/` |
| `docker/evo/demo-package/` | the stand's own glue (`evo-saas-demo/stand`): prices per level, the sign-up confirmation, template helpers, the store's catalogue, test readers; unit tests in `tests/` |
| `docker/site/` | the Latte templates (`views/`) and the CSS, SVG ads and posters (`assets/`) |
| `docker/inspector/` | the MCP Inspector image |
| `docker/seed/seed.php` | the seed and the scenario commands; mounted read-only into the seed container |
| `docs/scenarios/*.md` | one walkthrough per scenario, with output recorded on a live stand |

## Conventions

- **Compose project and names.** Project `evo-saas-demo`; built images are
  `<project>-evo:dev`, `<project>-stripe-checkout:dev` and `<project>-inspector:dev`, so a second
  stand never retags the first's. Pulled images keep a pinned tag (`mariadb:10.11`,
  `axllent/mailpit:v1.27`, `stripe/stripe-mock:v0.207.0`).
- **Ports.** The block 8631-8638 on 127.0.0.1, ten above evo-shop-demo's so the numbers match by
  role: 8631 site, 8634 the Stripe Checkout mock, 8635 Mailpit, 8636 and 8637 the MCP Inspector;
  8632, 8633 and 8638 are reserved for later slices and not checked yet. A second stand uses 8731-8738.
- **Secrets.** Generated per stand by `bin/demo.sh` into `secrets/` (gitignored;
  `secrets/projects/<project>/` for another compose project), written once and passed to the
  containers as compose secrets (`*_FILE` variables).
- **Paths.** Committed files hold relative paths only; machine-specific paths go into `.env`.
- **Idempotent seed.** Everything is looked up by a natural key (alias, group name, e-mail) before
  it is created; ids are kept in `core/custom/demo-seed.json`.
- **Uncached by default.** Pages that depend on the reader or the request are not cacheable. The
  free articles are cacheable on purpose, and every reader-dependent part of their template is an
  uncached snippet: `verify` proves that the page cache never hands one reader's variant to
  another.
- **No outside requests at run time.** House ads are local files, the Google button has
  placeholder keys, mail goes to Mailpit, Stripe is a local mock with generated fake keys; `verify` fails on any `src`, `href` or `action` that
  points to another host.
- **Scope.** Every command acts on the compose project only; no `prune`, no `--remove-orphans`.

## Package versions

`PACKAGES` in `.env` picks the sources (stage `sources-<PACKAGES>` of `docker/evo/Dockerfile`):

- `github` (default): `docker/evo/sources.lock`, one row per source (name, `github` or `packagist`,
  repository, ref, commit, Composer package, version). `bin/demo.sh pin` rewrites it from the
  current heads and picks `packagist` whenever a release has the same code.
- `local`: the working copies named by `EVO_SRC`, `AFINA_SRC`, `AFINASTRIPE_SRC`, `AVOUCHER_SRC`,
  `ALATTEX_SRC`, `ASOCIALAUTH_SRC` and `EMCP_SRC`, relative to this repository; the image copies
  their current files, uncommitted changes included. aFina, aFinaStripe and aVoucher get the
  version `<major>.<minor>.x-dev` of their checkout's latest tag (aFinaStripe requires aFina by
  version).
- `packagist`: `docker/evo/composer.packagist.json`, with the CMS tree from `EVO_SRC`.

The image build lists the installed versions:

```bash
bin/demo.sh compose exec evo cat /usr/local/share/demo-packages.txt
```
