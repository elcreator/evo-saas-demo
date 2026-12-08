# Scenario 3: A Gold course under lock, and a tier change

The course pages are public: description, syllabus and "Included in Gold". The lessons are
private documents that only the Gold group reads. Visitors, Free and Silver readers get **401** and
an upsell page; after a tier change the same session sees the new level on its next request,
without signing in again.

Packages: Evolution CMS (user and document groups, `privateweb`, 401 and `unauthorized_page`,
`\UserManager::setGroups`), aPaywall (`[!aPaywallUpsell!]`, the session's groups refreshed on
every request), the stand package (`Tiers`).

Output recorded on a live stand (`bin/demo.sh up`, default ports). Passwords come from
`bin/demo.sh credentials`.

## 1. The public course page

Open <http://localhost:8631/courses/night-photography/>:

```text
HTTP 200
<h1>Night photography
Included in Gold
- Long exposures after dark
- Star trails and the Milky Way
- City lights and light trails
```

## 2. A visitor on a lesson

Click the first lesson,
<http://localhost:8631/courses/night-photography/long-exposures-after-dark/>. The core answers
**401** and shows the `unauthorized_page`, *Members only*. Its `[!aPaywallUpsell!]` names the
refused lesson and the level it needs, links to the pricing page and, for a visitor, offers a
sign-in that returns to the lesson:

```text
HTTP 401
<p class="eyebrow">Members only
<h1>Long exposures after dark
“Long exposures after dark” is for Gold members.
<a class="paywall-upsell__upgrade" href="/pricing/">Upgrade to Gold</a>
<a class="paywall-upsell__signin" href="/login/?return=%2Fcourses%2Fnight-photography%2Flong-exposures-after-dark%2F">Already a member? Sign in</a>
```

The pricing and sign-in pages and the `return` parameter are `pages` in
[docker/evo/aPaywall.php](../../docker/evo/aPaywall.php). A signed-in reader below Gold gets the
same block without the sign-in link.

## 3. Free, Silver and Gold

```text
  ok    jana (Free): Gold lesson, 401  HTTP 401, 3 ad slot(s)
  ok    silvia (Silver): Gold lesson, 401 HTTP 401, 0 ad slot(s)
  ok    gustav (Gold): Gold lesson     HTTP 200, 0 ad slot(s)
```

Gustav gets the lesson with its poster and text; Jana and Silvia get the Members only page with
"Upgrade to Gold".

How it is built: the level Gold is the user group `Gold members` (aPaywall's `levels`), which reads
the document groups `Course: Night photography` and `Course: Portraits` on the web (`Tiers::ACCESS`).
The seed checks the result:

```text
== Seed state
aPaywall: 3 levels, lowest first: free < silver < gold.
aPaywall: 0 products.
  ok    privateweb = 1 on 6 Gold lessons
  ok    privateweb = 0 on 12 articles and course pages (the members' articles show a teaser)
  ...
  ok    6 pages need gold (aPaywall)
  ok    unauthorized_page is Members only
```

## 4. A tier change without a new sign-in

Jana is Free. Sign in as `jana.test@example.test` and open the lesson: 401 and "Upgrade to Gold".
Keep the browser open and give her Gold (the membership manager can do the same in the manager,
*Users*, *User groups*):

```console
$ bin/demo.sh tier jana.test@example.test gold
jana.test@example.test: free -> gold (groups: Gold members)
The reader's next request counts with the new level, in the same session: aPaywall reloads the session's
groups on every page (no new sign-in).
```

Reload the lesson in the same browser: **200**, the lesson text, and no ads. The core reads the
document groups into the session only at sign-in; aPaywall recomputes them on `OnWebPageInit`, before
the core checks access, and rewrites the session when they differ. `verify` walks Jana through the
levels with one cookie jar, signed in once:

```text
== A level change counts on the next request of the same session (Jana, no new sign-in)
  ok    jana, now Silver: Critiques, full text HTTP 200, 0 ad slot(s)
  ok    jana, now Silver: Gold lesson, 401 HTTP 401, 0 ad slot(s)
  ok    jana, now Gold: Gold lesson    HTTP 200, 0 ad slot(s)
  ok    jana, Free again: Critiques, teaser HTTP 200, 3 ad slot(s)
  ok    jana, Free again: Gold lesson, 401 HTTP 401, 3 ad slot(s)
```

Back to Free:

```console
$ bin/demo.sh tier jana.test@example.test free
jana.test@example.test: gold -> free (groups: none)
```

`tier` keeps every group of the reader that is not a level group (`\UserManager::setGroups`
replaces the whole list, so the stand passes the full one) and raises aPaywall's access revision of
the reader.

## What to check

- The course page is public for everyone; lessons are 401 with "Upgrade to Gold" for visitors,
  Free and Silver, 200 for Gold.
- The visitor's sign-in link returns to the refused lesson.
- After a tier change the next request of the same session has the new level: lessons, articles and
  ads alike.
