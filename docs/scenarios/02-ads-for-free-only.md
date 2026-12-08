# Scenario 2: Ads for Free readers only, and the page cache

Visitors and Free readers see three house ads; Silver and Gold readers get pages with no ad markup
at all. The free articles stay in the core's page cache, and the cache never hands one reader's
variant to another.

Packages: Evolution CMS (page cache, uncached snippets), aLatteX (`{evoUncachedSnippet()}`), the
stand package (`AdSlot`, `Membership`, the snippet `saasAdSlot`; a temporary helper until aPaywall).

Output recorded on a live stand (`bin/demo.sh up`, default ports). Passwords come from
`bin/demo.sh credentials`.

## 1. A visitor sees three ad slots

Open <http://localhost:8631/basics/light-and-exposure/> in a private window: a banner under the
header, one inside the article and one in the sidebar. Each is a local SVG linking to the site's
own pages.

```console
$ curl -s http://localhost:8631/basics/light-and-exposure/ | grep -o 'data-ad-slot="[a-z]*"'
data-ad-slot="top"
data-ad-slot="inline"
data-ad-slot="sidebar"
```

## 2. Free, Silver, Gold

Sign in on <http://localhost:8631/login/> as each reader and open the same article. `verify`
does the same with one cookie jar per reader:

```text
== Paywall and ads by tier (visitor requests carry no cookie)
  ok    visitor: free article          HTTP 200, 3 ad slot(s)
  ok    jana (Free): free article      HTTP 200, 3 ad slot(s)
  ok    silvia (Silver): free article  HTTP 200, 0 ad slot(s)
  ok    gustav (Gold): free article    HTTP 200, 0 ad slot(s)
```

For Silver and Gold the snippet prints nothing: there is no hidden banner, no `data-ad-slot` and
no ad picture in the HTML.

```console
$ curl -s -b tmp/s.txt http://localhost:8631/basics/light-and-exposure/ | grep -c 'class="ad '
0
```

## 3. The page cache

The Basics articles are cacheable. The first view stores the page in the core's page cache; the
ads and the header's account links are uncached snippets (`[!saasAdSlot!]`, `[!saasAccountNav!]`)
that the core runs on every request, cached page or not.

```console
$ bin/demo.sh compose exec evo ls core/storage/bootstrap/ | grep docid_
docid_6_4709e14e028ceb7774c771a7a49f808a.pageCache.php
```

`verify` clears the cache, then asks for the article as a visitor, as Gustav (Gold) and as a
visitor again; then clears it once more and lets Gustav fill it first:

```text
== Page cache: one free article, visitor -> Gold -> visitor, then Gold first after a cache clear
  ok    page served from the cache     docid_6_4709e14e028ceb7774c771a7a49f808a.pageCache.php
  ok    visitor, Gold, visitor         3/0/3 ad slots, same article text (b327828171eb)
  ok    Gold primes, then visitor      0/3 ad slots; no name, sign-in state or token in the visitor's page
```

The article text (between the `<!--article-body-->` markers) has the same hash for all three; only
the uncached parts differ.

## 4. No ad network

```text
== No requests to other hosts
  ok    /basics/light-and-exposure/    only the site's own URLs
  ...
```

No script, tracking pixel or request to another host; the ads are files under `assets/site/ads/`.

## What to check

- Visitor and Jana (Free): 3 ad slots. Silvia (Silver) and Gustav (Gold): none, in the HTML too.
- After Gustav views the article, a visitor still gets the ads and nothing of Gustav's (name, tier,
  sign-out link).
- Any paid tier removes all ads: `Tiers::ADS_HIDDEN_FROM` in `docker/evo/demo-package/src/Tiers.php`.
