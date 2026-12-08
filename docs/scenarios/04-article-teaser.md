# Scenario 4: An article: the teaser, then the full text

The Critiques and Techniques articles are for Silver and Gold. They are public documents: a visitor
or a Free reader gets the first paragraph and an "Upgrade to Silver" block, and the rest of the text
is not in the HTML at all. After an upgrade the same URL gives the full text, in the same session.

Packages: aPaywall (`[!aPaywallContent!]`, the `access_level` TV, levels from the configuration,
the session refresh), aLatteX (`{evoUncachedSnippet()}`).

Output recorded on a live stand (`bin/demo.sh up`, default ports). Passwords come from
`bin/demo.sh credentials`.

## 1. A visitor on a Silver article

Open <http://localhost:8631/critiques/a-street-portrait-at-dusk/> in a private window: the title,
the intro and the cover, the first paragraph fading out, then the upgrade block with
**Upgrade to Silver** and **Already a member? Sign in**. The three house ads are there too
([scenario 2](02-ads-for-free-only.md)).

The article template prints the text only through `{evoUncachedSnippet('aPaywallContent')}`, never
the content field itself. The whole text area as a visitor gets it:

```console
$ curl -s http://localhost:8631/critiques/a-street-portrait-at-dusk/ | sed -n '/<!--article-body-->/,/<!--\/article-body-->/p'
<!--article-body-->
<div class="paywall-teaser"><p>The reader sent a portrait of a flower seller taken just after sunset. The expression is the reason the picture works: a half smile, eyes straight into the lens.</p></div><div class="paywall-upsell" data-paywall-level="silver"><p class="paywall-upsell__text">The rest is for Silver members.</p><p class="paywall-upsell__actions"><a class="paywall-upsell__upgrade" href="/pricing/">Upgrade to Silver</a> <a class="paywall-upsell__signin" href="/login/?return=%2Fcritiques%2Fa-street-portrait-at-dusk%2F">Already a member? Sign in</a></p></div>
<!--/article-body-->
```

The second and third paragraphs are nowhere in the page:

```console
$ curl -s http://localhost:8631/critiques/a-street-portrait-at-dusk/ | grep -c 'A red shop sign sits right next to her head'
0
```

The article's level is its TV `access_level` (`silver`). The TV and its options come from aPaywall's
levels (the seed creates it as `php artisan apaywall:tv` does), and the teaser length is
`teaser.paragraphs = 1` in [docker/evo/aPaywall.php](../../docker/evo/aPaywall.php).

## 2. Free, Silver and Gold

```text
  ok    visitor: Critiques, teaser     HTTP 200, 3 ad slot(s)
  ok    jana (Free): Critiques, teaser HTTP 200, 3 ad slot(s)
  ok    silvia (Silver): Critiques, full text HTTP 200, 0 ad slot(s)
  ok    gustav (Gold): Critiques, full text HTTP 200, 0 ad slot(s)
```

`verify` checks the first paragraph is there for everyone, the second and third only for Silver and
Gold, "Upgrade to Silver" only below Silver, and the sign-in link only for a visitor (Jana is signed
in already).

## 3. The upgrade, in the same session

Sign in as `jana.test@example.test` (Free) and open the article: the teaser. Keep the browser open and
give her Silver:

```console
$ bin/demo.sh tier jana.test@example.test silver
jana.test@example.test: free -> silver (groups: Silver members)
The reader's next request counts with the new level, in the same session: aPaywall reloads the session's
groups on every page (no new sign-in).
```

Reload: the full article, and no ads. The header shows her tier as Silver, and
<http://localhost:8631/account/> says "Critiques and Techniques: open". aPaywall reads the level from
the user groups in the database on every request, so nothing waits for a new sign-in:

```text
== A level change counts on the next request of the same session (Jana, no new sign-in)
  ok    jana, now Silver: Critiques, full text HTTP 200, 0 ad slot(s)
  ...
  ok    jana, Free again: Critiques, teaser HTTP 200, 3 ad slot(s)
```

Back to Free, and the teaser returns on the next request:

```console
$ bin/demo.sh tier jana.test@example.test free
jana.test@example.test: silver -> free (groups: none)
```

## What to check

- Visitor and Free: the first paragraph, "Upgrade to Silver", and none of the rest of the text in the
  page source.
- Silver and Gold: the full text, no upgrade block, no ads.
- A tier change shows on the next page view of the same session, both ways.
