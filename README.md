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
| EVO manager | <http://localhost:8631/manager/>: `admin`, or `manager` (role Membership manager) |
| Mailpit | <http://localhost:8635/>: confirmation and password reset mails |
| MCP Inspector | <http://localhost:8636/> (link with token printed by `up`): the site's MCP tools as an AI agent sees them |
| Terminal | <http://localhost:8631/term/> |

`bin/demo.sh credentials` prints the sign-ins again; [Scenarios](#scenarios) has the walkthroughs.

## Requirements

- Docker with Compose v2, and at least 4 GB of free disk for the first build (`up` checks it). On Windows, run
  `bin/demo.sh` from Git Bash; it calls `docker.exe`.
- The ports 8631 and 8635-8637 free on 127.0.0.1 (other ports: set `DEMO_*_PORT` in `.env`).
- Network access during the build (GitHub, Packagist, Docker Hub). No token: every package of this stand is public.

## The stack in short

Each package below is described in [docs/stack.md](docs/stack.md): what its main branch does today
and where the stand shows it.

- **Site:** Evolution CMS 3.5 (user and document groups, `privateweb`, the page cache), aLatteX
  (Latte templates), aSocialAuth (sign-in and Free sign-up).
- **AI:** eMCP (MCP endpoint), with the official MCP Inspector as the client.

## About

A runnable demo of a membership site on Evolution CMS: **Frame & Light**, a photography school with
free articles, members-only critiques and techniques, and Gold video courses. Tiers are plain EVO
user groups and document groups; ads show only to visitors and Free readers. Everything runs
locally in Docker, with no hosted service in between.

This is the first slice of the stand. It uses only what the packages can do today: there is no
payment yet, a tier is given by the membership manager (or `bin/demo.sh tier`). Subscriptions,
one-off purchases and downloads come with later slices.

## Tiers

Prices in EUR, VAT 20 % included; a year costs ten months. They live in one place,
`docker/evo/demo-package/src/Tiers.php`, which the pricing page, the ads and the seed read.

| | Free | Silver | Gold |
|---|---|---|---|
| A month | 0 | 6.90 | 14.90 |
| A year | 0 | 69.00 | 149.00 |
| Basics (free articles) | yes | yes | yes |
| Critiques and Techniques | locked (401, upsell page) | yes | yes |
| Course pages (description, syllabus) | yes | yes | yes |
| Course lessons | locked | locked | yes |
| House ads (3 slots: top, inside the article, sidebar) | shown | none | none |

Any paid tier removes every ad (`Tiers::ADS_HIDDEN_FROM`). The buttons on the pricing page say
"Coming soon".

How a tier is built from what the core has:

| EVO user group | reads the EVO document groups (web) |
|---|---|
| `Silver members` | `Member articles` (Critiques and Techniques) |
| `Gold members` | `Member articles`, `Course: Night photography`, `Course: Portraits` (the lessons; course pages stay public) |

A reader with neither group is Free. The core marks every document of those document groups
`privateweb`; a reader without access gets **401** and the `unauthorized_page`, here the
**Members only** page with links to the tiers and to sign in. Every article, course and lesson has
the TV `access_level` (`free`, `silver`, `gold`).

## Packages and what they do here

| Package | Used for |
|---|---|
| [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5 on PHP 8.4, MariaDB | the site and its manager; user and document groups as tiers, `privateweb`, 401 and `unauthorized_page`, the page cache |
| aLatteX | every template is Latte (`docker/site/views/`); `{evoUncachedSnippet()}` for everything that depends on the reader |
| aSocialAuth | sign-in with e-mail and password, Free sign-up, password reset; the Google button sends the browser to Google with a placeholder client id, where Google refuses the unknown client |
| eMCP | MCP endpoint `/mcp/content` for AI agents, with its `evo.*` content tools |
| `evo-saas-demo/stand` (`docker/evo/demo-package`) | the stand's own glue: tier settings, the reader's tier, house ads, the sign-up confirmation mail, helpers for the templates |

## Services and ports

All ports are bound to 127.0.0.1. `bin/demo.sh up` refuses to start when one of them is taken.

| Port | Service |
|---|---|
| 8631 | the site: pages, EVO manager, terminal at `/term/`, eMCP at `/mcp/content` |
| 8632-8634 | reserved for later slices (ERP, the site without a shop, the Stripe mock) |
| 8635 | Mailpit: every mail the site sends |
| 8636, 8637 | MCP Inspector (official web UI) and its proxy |
| 8638 | reserved (S3 storage for downloads) |

## Commands

```bash
bin/demo.sh up            # the whole stand; idempotent
bin/demo.sh credentials   # every URL, sign-in and token of this stand
bin/demo.sh verify        # URLs, paywall and ads per tier, page cache, no external hosts, MCP tools
bin/demo.sh tier jana.test@example.test silver   # give a reader a tier (free, silver, gold)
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
| Account: tier and what it opens | <http://localhost:8631/account/> |

Listings show every article with its tier badge, the locked ones included: title and intro only,
never the text, and the same for every reader.

## What the seed creates

`bin/demo.sh seed` is idempotent (everything is found by alias, name or e-mail); `up` runs it.

| | |
|---|---|
| Templates | `site-home`, `site-section`, `site-article`, `site-course`, `site-lesson`, `site-pricing`, `site-login`, `site-account`, `site-members-only`, `site-page` (Latte; layout `site-base.latte`) |
| Content | Basics: 4 free articles (cacheable); Critiques and Techniques: 3 articles each (Silver); Courses: Night photography and Portraits, 3 lessons each (Gold) |
| Pictures | cover pictures drawn by the seed with PHP GD, SVG house ads and posters; no third-party images |
| TV | `access_level` (`free`, `silver`, `gold`) on articles, courses and lessons |
| Groups | user groups `Silver members`, `Gold members`; document groups `Member articles`, `Course: Night photography`, `Course: Portraits`; web access as in [Tiers](#tiers); `privateweb` recomputed |
| Settings | site name Frame & Light, friendly URLs, chunk processor aLatteX, page cache on, `unauthorized_page` = Members only, mail to Mailpit from `hello@framelight.example.test` |
| Users | `admin`, `manager` (Membership manager), Jana (Free), Silvia (Silver), Gustav (Gold) |
| MCP | eMCP tokens for `admin` and `manager`, and the Inspector catalogue |

## Scenarios

| # | Scenario |
|---|---|
| 1 | [Free sign-up](docs/scenarios/01-free-signup.md) |
| 2 | [Ads for Free readers only, and the page cache](docs/scenarios/02-ads-for-free-only.md) |
| 3 | [A Gold course under lock, and a tier change](docs/scenarios/03-gold-course-locked.md) |

What `bin/demo.sh verify` checks, and what to check by hand:

- a visitor gets a free article with 3 ad slots (`data-ad-slot`), and **401** with the Members only
  page on a Critiques article and on a lesson;
- Jana (Free) sees the ads and gets 401 on Critiques; Silvia (Silver) gets **no ad markup** in the
  HTML, Critiques 200, the lesson 401; Gustav (Gold) gets no ads and the lesson 200;
- the free article comes from the core's page cache, and visitor -> Gold -> visitor gives 3/0/3 ad
  slots with the same article text; after a cache clear Gold first, then a visitor: 3 slots and no
  trace of Gustav;
- no page links or loads anything from another host (the Google button is the site's own
  `/asocialauth/google`);
- the MCP Inspector lists the `evo.*` tools for both tokens; `/mcp/content` without a token is 401.

## Mocks

| Real thing | On the stand |
|---|---|
| Mail | Mailpit |
| Ads | house ads: local SVG pictures linking to the site's own pages; no ad network, script, tracking or request to another host |
| Lesson videos | a local SVG poster and the lesson text; no external player |
| Google sign-in | placeholder OAuth keys: the button reaches Google's authorization endpoint, which refuses the unknown client |
| Payments | none yet: the pricing buttons say "Coming soon" |

## Stand workarounds

These work around gaps outside the stand; each is marked in the code:

- **Ads and the reader's tier come from a stand helper.** `Membership` and `AdSlot` in
  `docker/evo/demo-package` read the reader's groups from the database on every request and print
  the house ads through the uncached snippet `saasAdSlot`. They are temporary, until the aPaywall
  package takes them over. The core's `isMemberOfWebGroup()` is not used: it looks fresh only
  because of a session key mismatch in the core, and with a manager session open it answers with
  the manager's groups.
- **A tier change needs a new sign-in for members-only pages.** The core reads the document groups
  into the session at sign-in only, so after `bin/demo.sh tier` (or a group change in the manager)
  the ads change on the next page view, but locked pages open after the reader signs in again.
- **The sign-up confirmation mail.** aSocialAuth creates password accounts unverified and leaves
  the confirmation mail to the site; the core refuses to sign in an unverified user. The stand
  sends the mail on `OnUserFormSave` with the core's own verification key, and `/saas/confirm`
  checks it (`SignupConfirmation`).
- **The article template is held in the database.** The core never caches a page rendered from a
  file template (it sets `cacheable = 0` for it). To show that the page cache does not mix up
  readers, the seed loads `views/site-article.latte` into the database template `site-article`;
  every other template is a file.
- **The page cache is switched on.** A fresh install has `enable_cache` unset; the seed sets it.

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
- the stand job: `bin/demo.sh up` from a clean checkout on `ubuntu-latest` (PACKAGES=github), then
  `bin/demo.sh verify`. On a failure it uploads the compose logs and the `verify` output as the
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
