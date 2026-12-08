# Scenario 1: Free sign-up

A visitor creates a Free account with e-mail and password, confirms the address from the mail and
signs in. A Free reader sees the Basics with house ads; members-only pages stay locked.

Packages: aSocialAuth (forms, sign-in, password reset), Evolution CMS (`\UserManager`, the
`verified` flag), the stand package (`SignupConfirmation`). Mail goes to Mailpit.

Output recorded on a live stand (`bin/demo.sh up`, default ports).

## 1. Open the sign-up form

Click **Join free** in the header, or open <http://localhost:8631/register/>.

```console
$ curl -s http://localhost:8631/register/ | grep -o "<h1>[^<]*"
<h1>Join free
```

The form asks for an e-mail, a name and the password twice (aSocialAuth's `register` form,
switched on by `credentials.register` in the stand's settings).

## 2. Sign up

Fill in `mia.reader@example.test`, `Mia Reader` and a password, then **Create an account**. The form
returns to the page with aSocialAuth's message:

```text
HTTP/1.1 302 Found
Location: http://localhost:8631/register/

Your account has been created.
```

The account exists with role 0, no groups (the Free tier) and `verified = 0`.

## 3. Signing in before the confirmation is refused

On <http://localhost:8631/login/> with the new address and password:

```text
User verification required!
```

The core refuses to sign in an unverified user.

## 4. The confirmation mail

Open Mailpit at <http://localhost:8635/>:

```text
Frame & Light <hello@framelight.example.test> -> mia.reader@example.test | Confirm your Frame & Light account
```

The mail holds one link, with the core's verification key (`\UserManager::getVerifiedKey`):

```text
http://localhost:8631/saas/confirm?user=mia.reader&key=<32 hex characters>
```

## 5. Confirm and sign in

Click **Confirm my e-mail address**. `/saas/confirm` checks the key (`\UserManager::verified`) and
sends you to the sign-in page:

```text
HTTP/1.1 302 Found
Location: http://localhost:8631/login/?confirmed=1

Your e-mail address is confirmed. Sign in below.
```

Sign in with the address and password:

```text
HTTP/1.1 302 Found
Location: http://localhost:8631/account/

Signed in as Mia Reader (mia.reader@example.test).
```

The link works once. Opened again, or with a wrong key, it leads to the sign-in page with
*This confirmation link is not valid (any more).*:

```text
Location: http://localhost:8631/login/?confirmed=0
```

## 6. What a Free reader gets

<http://localhost:8631/account/>:

```text
Signed in as Mia Reader (mia.reader@example.test).
Your tier: Free
- Basics: free articles
- Critiques and Techniques: Silver and Gold
- Video course lessons: Gold
- Ads: shown
```

The free article <http://localhost:8631/basics/light-and-exposure/> carries the 3 house ads, and a
Critiques article answers 401 with the Members only page:

```console
$ curl -s -b tmp/mia.txt http://localhost:8631/basics/light-and-exposure/ | grep -c 'data-ad-slot='
3
$ curl -s -o /dev/null -w '%{http_code}\n' -b tmp/mia.txt http://localhost:8631/critiques/a-street-portrait-at-dusk/
401
```

## 7. Password reset

**Forgot your password?** on the sign-in page opens aSocialAuth's `recover` form
(`/login/?form=recover`). Send it with `mia.reader@example.test`:

```text
If that address has an account, a reset link is on its way.
```

Mailpit holds:

```text
Frame & Light <hello@framelight.example.test> -> mia.reader@example.test | Reset your password
```

Its link opens the reset page (`credentials.reset_path`) with the token,
`http://localhost:8631/reset-password/?hash=<32 hex characters>`, where the new password is set.

## What to check

- The sign-up creates a Free account: no group, role 0, no manager access.
- The confirmation and reset mails arrive in Mailpit, nowhere else.
- An unconfirmed account cannot sign in; a used link cannot be used again.
