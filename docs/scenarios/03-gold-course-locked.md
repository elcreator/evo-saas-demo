# Scenario 3: A Gold course under lock, and a tier change

The course pages are public: description, syllabus and "Included in Gold". The lessons are
private documents that only the Gold group reads. A tier change shows the ads change at once, and
locked pages open after the reader signs in again.

Packages: Evolution CMS (user and document groups, `privateweb`, 401 and `unauthorized_page`,
`\UserManager::setGroups`), the stand package (`Tiers`, `Membership`).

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
**401** and shows the `unauthorized_page`, *Members only*, with the title of the refused page,
links to the tiers and a sign-in link that returns to the lesson:

```text
HTTP 401
<p class="eyebrow">Members only
<h1>Long exposures after dark
href="/pricing/"
href="/login/?return=%2Fcourses%2Fnight-photography%2Flong-exposures-after-dark%2F"
```

The Silver article <http://localhost:8631/critiques/a-street-portrait-at-dusk/> behaves the same
for a visitor or a Free reader.

## 3. Silver and Gold

```text
  ok    silvia (Silver): Critiques     HTTP 200, 0 ad slot(s)
  ok    silvia (Silver): Gold lesson   HTTP 401, 0 ad slot(s)
  ok    gustav (Gold): Critiques       HTTP 200, 0 ad slot(s)
  ok    gustav (Gold): Gold lesson     HTTP 200, 0 ad slot(s)
```

Gustav gets the lesson with its poster and text; Silvia gets the Members only page.

How it is built: `Gold members` reads the document groups `Member articles`,
`Course: Night photography` and `Course: Portraits` on the web; `Silver members` reads
`Member articles`. The seed checks the result:

```text
== Seed state
  ok    privateweb = 1 on 12 member articles and lessons
  ok    privateweb = 0 on 6 Basics articles and course pages
  ok    unauthorized_page is Members only
```

## 4. A tier change and signing in again

Jana is Free. Sign in as `jana.test@example.test`:

```text
free article: 3 ad slots; Critiques: HTTP 401
```

Give her Silver (the membership manager can do the same in the manager, *Users*, *User groups*):

```console
$ bin/demo.sh tier jana.test@example.test silver
jana.test@example.test: free -> silver (groups: Silver members)
Ads change on the next page view. Members-only pages follow after the reader signs in again: the core reads the
document groups into the session at sign-in only (aPaywall lifts this in a later slice).
```

In the same session, the ads are gone at once, but Critiques is still locked:

```text
free article: 0 ad slots; Critiques: HTTP 401
```

After **Sign out** and signing in again:

```text
free article: 0 ad slots; Critiques: HTTP 200
```

Back to Free:

```console
$ bin/demo.sh tier jana.test@example.test free
jana.test@example.test: silver -> free (groups: none)
```

`tier` keeps every group of the reader that is not a tier group (`\UserManager::setGroups`
replaces the whole list, so the stand passes the full one).

## What to check

- The course page is public for everyone; lessons are 401 for visitors, Free and Silver, 200 for
  Gold.
- The Members only page names the refused page and returns to it after sign-in.
- After a tier change the ads follow at once; locked pages follow after a new sign-in.
