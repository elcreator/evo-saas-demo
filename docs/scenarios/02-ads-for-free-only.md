# Scenario 2: Ads for Free readers only, and the page cache

Visitors and Free readers see three house ads; Silver and Gold readers get pages with no ad markup
at all. The free articles stay in the core's page cache, and the cache never hands one reader's
variant to another.

Packages: aPaywall (`[!aPaywallAds!]`, the reader's level, `Cache-Control: private` and the level in
the page cache key), Evolution CMS (page cache, uncached snippets), aLatteX
(`{evoUncachedSnippet()}`).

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

The templates call `{evoUncachedSnippet('aPaywallAds', ['slot' => 'top'])}`, which prints
`[!aPaywallAds? &slot=`top`!]`. The slots are configured in
[docker/evo/aPaywall.php](../../docker/evo/aPaywall.php) (`ads.slots`: picture, size, alt text and
link), and `ads.hide_from = silver` makes any paid level remove them all. One slot:

```html
<aside class="paywall-ad paywall-ad--top" data-ad-slot="top"><a href="/pricing/"><img src="/assets/site/ads/top.svg" alt="Read without ads on any paid tier" width="970" height="120" loading="lazy"></a><small class="paywall-ad__label">House ad</small></aside>
```

## 2. Free, Silver, Gold

Sign in on <http://localhost:8631/login/> as each reader and open the same article. `verify`
does the same with one cookie jar per reader:

```text
== Teaser, lock and ads by level (visitor requests carry no cookie)
  ok    visitor: free article          HTTP 200, 3 ad slot(s)
  ok    jana (Free): free article      HTTP 200, 3 ad slot(s)
  ok    silvia (Silver): free article  HTTP 200, 0 ad slot(s)
  ok    gustav (Gold): free article    HTTP 200, 0 ad slot(s)
```

For Silver and Gold the snippet prints nothing: there is no hidden banner, no `data-ad-slot` and
no ad picture in the HTML.

```console
$ curl -s -b tmp/s.txt http://localhost:8631/basics/light-and-exposure/ | grep -c 'paywall-ad'
0
```

## 3. The page cache

The Basics articles are cacheable. The ads, the article text (`[!aPaywallContent!]`) and the
header's account links are uncached snippets, which the core runs on every request, cached page or
not. With `cache_type = 2`, aPaywall also adds the reader's sign-in state, level and document groups
to the page cache key, so each variant has its own file:

```console
$ bin/demo.sh compose exec evo ls core/storage/bootstrap/ | grep docid_6
docid_6_4709e14e028ceb7774c771a7a49f808a_paywall-guest-free-0.pageCache.php
docid_6_4709e14e028ceb7774c771a7a49f808a_paywall-user-gold-17f8af97ad4a.pageCache.php
```

Responses that depend on the level are kept out of shared caches:

```console
$ curl -s -i http://localhost:8631/basics/light-and-exposure/ | grep -iE '^(cache-control|vary)'
Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0
Vary: Cookie,Accept-Encoding
```

`verify` clears the cache, then asks for the article as a visitor, as Gustav (Gold) and as a
visitor again; then clears it once more and lets Gustav fill it first:

```text
== Page cache: one free article, visitor -> Gold -> visitor, then Gold first after a cache clear
  ok    page served from the cache     2 file(s): docid_6_4709e14e028ceb7774c771a7a49f808a_paywall-guest-free-0.pageCache.php docid_6_4709e14e028ceb7774c771a7a49f808a_paywall-user-gold-17f8af97ad4a.pageCache.php
  ok    visitor, Gold, visitor         3/0/3 ad slots, same article text (b327828171eb)
  ok    visitor before and after Gold  identical responses
  ok    visitor and Gold differ only so the 3 ad slots and the header's account links; no ad markup for Gold
  ok    headers                        Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0; Vary: Cookie,Accept-Encoding
  ok    Gold primes, then visitor      0/3 ad slots; no name, sign-in state or token in the visitor's page
```

The two visitor responses are byte for byte the same. The Gold response is the same page without
the three `<aside class="paywall-ad ...">` slots and with Gustav's name in the header.

## 4. No ad network

```text
== No requests to other hosts
  ok    /basics/light-and-exposure/    only the site's own URLs
  ...
```

No script, tracking pixel or request to another host; the ads are files under `assets/site/ads/`.
aPaywall drops any slot link or picture with a scheme or another host.

## What to check

- Visitor and Jana (Free): 3 ad slots. Silvia (Silver) and Gustav (Gold): none, in the HTML too.
- After Gustav views the article, a visitor gets exactly the page the first visitor got.
- Any paid level removes all ads: `ads.hide_from` in `docker/evo/aPaywall.php`. Setting it to
  `gold` would leave the ads to Silver; a slot can also name its own level,
  `[!aPaywallAds? &slot=`top` &hide_from=`gold`!]`.
