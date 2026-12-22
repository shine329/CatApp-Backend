# Deploying the CatApp backend to Railway

Status: **written 16 Dec 2026, not yet tried.** The Docker image has never been
built (no Docker on the development PC); the first build happens on Railway.

> **This gives you a test server, not production.** Real SMS (MSG91) and real
> email are not built yet. On this server the OTP codes and email links are
> written to Railway's logs, so only you and your team can sign in. Don't give
> it to real customers until the MSG91 driver exists.

## What gets created

One Railway project with five services:

| Service | What it is | Start |
|---|---|---|
| `api` | Laravel web app (FrankenPHP), public URL | `CONTAINER_ROLE=web`: migrates, then serves |
| `worker` | Background jobs | `CONTAINER_ROLE=worker`: `queue:work` |
| `scheduler` | Timed jobs | `CONTAINER_ROLE=scheduler`: `schedule:work` |
| `Postgres` | Railway PostgreSQL | — |
| `Redis` | Railway Redis (queue, cache, sessions) | — |

Plus one S3-compatible bucket for uploads (a Railway bucket, or Cloudflare R2).

All three app services use the same image: `docker/railway/Dockerfile`,
selected by `railway.json`. `docker/railway/start.sh` picks the role.

Region: pick **Southeast Asia (Singapore)**, the closest to India. Railway has
no India region; this differs from the design's AWS Mumbai choice (§ 15).

## Step 1 — Accounts and tools (you)

1. Create a Railway account at railway.com and add a payment method (Hobby plan is enough to start).
2. Install the CLI and sign in:
   ```powershell
   npm i -g @railway/cli
   ```
   ```powershell
   railway login
   ```

## Step 2 — Create the project and databases

1. In the Railway dashboard: **New Project → Empty Project**. Name it `catapp`.
2. **+ Create → Database → PostgreSQL.** Rename it `Postgres` if it isn't already.
3. **+ Create → Database → Redis.** Rename it `Redis` if it isn't already.
4. **+ Create → Empty Service** three times, named `api`, `worker` and `scheduler`.
5. Project **Settings → set the region** to Southeast Asia for every service
   (or in each service: Settings → Deploy → Region).

## Step 3 — Make the secrets (on this PC)

Run these in `catapp-backend` and keep the output somewhere safe (a password
manager). **Never change them once real data exists**: phone numbers and
emails are encrypted with them.

```powershell
php artisan key:generate --show
```
```powershell
php -r "echo base64_encode(random_bytes(48)), PHP_EOL;"
```

The first is `APP_KEY`, the second is `BLIND_INDEX_KEY`. Use new values: never
the ones from your local `.env`.

## Step 4 — Shared variables

Project **Settings → Shared Variables**, add these, then share them with
`api`, `worker` and `scheduler`:

```
APP_NAME=CatApp
APP_ENV=staging
APP_DEBUG=false
APP_KEY=<from step 3>
BLIND_INDEX_KEY=<from step 3>
APP_TIMEZONE=UTC
LOG_CHANNEL=stderr
LOG_LEVEL=info
TRUSTED_PROXIES=*

DB_CONNECTION=pgsql
DB_URL=${{Postgres.DATABASE_URL}}

REDIS_CLIENT=phpredis
REDIS_URL=${{Redis.REDIS_URL}}
QUEUE_CONNECTION=redis
CACHE_STORE=redis
SESSION_DRIVER=redis
SESSION_LIFETIME=720
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax

# Test server only: codes and email links go to the logs (see top of this file).
SMS_DRIVER=log
SMS_LOG_PATH=php://stderr
MAIL_MAILER=log
MAIL_FROM_ADDRESS=no-reply@catapp.local

UPLOADS_DISK=s3_private
AWS_ACCESS_KEY_ID=<bucket key>
AWS_SECRET_ACCESS_KEY=<bucket secret>
AWS_DEFAULT_REGION=auto
AWS_PRIVATE_BUCKET=<bucket name>
AWS_ENDPOINT=<bucket endpoint URL>
AWS_USE_PATH_STYLE_ENDPOINT=true
```

`APP_URL`, `CONSOLE_URL`, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_DOMAIN` and
`CORS_ALLOWED_ORIGINS` are set in step 6, once the address is known.

**Bucket:** create a Railway bucket (**+ Create → Bucket**, if your plan
offers it) or a Cloudflare R2 bucket, keep it private, and copy its access
key, secret, name and endpoint into the `AWS_*` values above.

## Step 5 — Per-service settings

| Service | Variable | Settings |
|---|---|---|
| `api` | `CONTAINER_ROLE=web` | Networking → **Generate Domain** (port 8080). Deploy → Healthcheck path `/up` |
| `worker` | `CONTAINER_ROLE=worker` | No domain, no healthcheck |
| `scheduler` | `CONTAINER_ROLE=scheduler` | No domain, no healthcheck. **Exactly one replica** |

## Step 6 — Addresses

With the generated domain, e.g. `catapp-api-production.up.railway.app`, add to
the shared variables:

```
APP_URL=https://catapp-api-production.up.railway.app
CONSOLE_URL=https://<where the console will live>
```

That is enough for the **mobile app**.

For the **console** (cookie sign-in), the console and API must be under one
domain you own. `up.railway.app` addresses can't share cookies with each
other. For example, with `api.catapp.in` and `console.catapp.in`:

1. `api` → Settings → Networking → **Custom Domain** → `api.catapp.in`, and add the DNS record Railway shows.
2. Set:
   ```
   APP_URL=https://api.catapp.in
   CONSOLE_URL=https://console.catapp.in
   SESSION_DOMAIN=.catapp.in
   SANCTUM_STATEFUL_DOMAINS=console.catapp.in
   CORS_ALLOWED_ORIGINS=https://console.catapp.in
   ```

## Step 7 — Deploy

From `catapp-backend`:

```powershell
railway link
```
Pick the `catapp` project. Then upload and build each service:

```powershell
railway up --service api
```
```powershell
railway up --service worker
```
```powershell
railway up --service scheduler
```

`railway up` uploads this folder (`.env`, `vendor` and logs are excluded by
`.gitignore` / `.railwayignore` / `.dockerignore`). The `api` container runs
the database migrations before it starts serving.

Alternative: push `catapp-backend` to a private GitHub repository and connect
each service to it (Settings → Source); then every push deploys.

## Step 8 — Starting data and your admin user

Open a shell in the running `api` container:

```powershell
railway ssh --service api
```
Inside it:
```sh
php artisan catapp:create-user you@yourdomain.in "Your Name" --role=super_admin
```

The second command prints a generated password once: store it in your
password manager. First console sign-in asks you to set up an authenticator app.

**Optional: no authenticator for the Super Admin and executives.** Set `MFA_SKIP_SUPER_ADMIN=true` on the service and redeploy. A Super Admin, or an executive whose only role is Customer Care Executive, who has not set up an authenticator then signs in with the password alone; each such sign-in is audited as `auth.mfa_skipped`. All other staff (including an executive who also holds another staff role), and anyone who has enrolled, still need a code. Remove the variable to require codes again.

Roles, the catalogue, content and FAQs load automatically: every `api` start runs `php artisan catapp:seed-reference`. It adds missing roles, and loads the catalogue and content only while those tables are empty, so staff edits are never overwritten. To deliberately reset the seeded rows, run `php artisan db:seed --force` by hand.

## Step 9 — Check it

```powershell
curl https://<your-api-domain>/up
```
```powershell
curl https://<your-api-domain>/api/v1/public/support/faqs
```

The first returns 200, the second the 8 FAQs. In the Railway dashboard,
`worker` and `scheduler` should show "Active" with no restarts.

## Step 10 — Point the mobile app at it

```powershell
flutter run --dart-define=CATAPP_USE_MOCK=false --dart-define=CATAPP_API_BASE_URL=https://<your-api-domain>/api/v1
```

Sign in with your phone number; the OTP code appears in the `api` service's
logs (search for `SMS (log driver, not sent)`).

While `SMS_DRIVER=log` and `APP_ENV` is not `production`, the OTP response also
carries the code as `devCode` and the app's code screen shows it (debug and
staging builds). Anyone can then sign in as any number; set `OTP_SHOW_CODE=false`
to stop it. Switching to real SMS (`msg91`) or production stops it too.

### Real SMS with MSG91

1. In MSG91, register the sender ID and an OTP template on DLT, then add it as an
   SMS **Flow** template, for example: `##otp## is your CatApp code. It expires in 5 minutes.`
2. Copy the template id (MSG91 → SMS → Templates) and an auth key (MSG91 → API).
3. On the `api` service set:

   ```
   SMS_DRIVER=msg91
   MSG91_AUTH_KEY=<auth key>
   MSG91_OTP_TEMPLATE_ID=<template id>
   MSG91_OTP_CODE_VAR=otp
   ```

   `MSG91_OTP_CODE_VAR` is the variable name in the template (`##otp##` → `otp`).
   Remove `SMS_LOG_PATH`. If MSG91 refuses a message, the app gets a 503
   "try again" and the reason (never the code) is in the `api` logs as
   `MSG91 refused the SMS`.

## Updating later

Run the three `railway up` commands again (or push to GitHub if connected).
Migrations run automatically on the `api` deploy.

## Before real customers use it

- Real SMS: switch to `SMS_DRIVER=msg91` (see "Real SMS with MSG91" above); the app then no longer receives the code.
- Email through Resend from your own verified domain (see "Sending real emails" below).
- `APP_ENV=production`.
- Remove `MFA_SKIP_SUPER_ADMIN` so the Super Admin needs an authenticator code again.
- Database backups: check Railway's Postgres backup settings for your plan.
- Decide whether Singapore hosting is acceptable instead of the design's India region (§ 15).

## Sending real emails (Resend)

Invitation and password-reset emails go through Resend's HTTP API, which works on every Railway plan.

1. Create an account at resend.com. Under **API Keys**, create a key with **Sending access** and copy it (it starts with `re_`).
2. On the CatApp-Backend service → **Variables**, set the following, then click **Deploy**:
   ```
   MAIL_MAILER=resend
   RESEND_KEY=<your key>
   MAIL_FROM_ADDRESS=onboarding@resend.dev
   MAIL_FROM_NAME=CatApp
   CONSOLE_URL=https://catapp-console.catapp7.workers.dev
   ```
   `CONSOLE_URL` is where the invitation and password-reset links point.
3. **Testing without a domain:** with `onboarding@resend.dev` as the sender, Resend only delivers to the email address you signed up with. Invite that address to try the flow.
4. **Emailing anyone:** in Resend → **Domains**, add your domain (e.g. `catapp.in`), add the DNS records it shows, wait for **Verified**, then set `MAIL_FROM_ADDRESS` to e.g. `no-reply@catapp.in` and deploy.

If sending fails, the user is still invited and the error is in the service logs (search for `Invitation email failed`). Fix the settings, then resend the invitation.

### Partner emails (M3b)

Partners get an email for a new quotation request, when their quotation is shown to the customer, when the customer chose another offer, and for bookings (please confirm, confirmed, updated). Emails go to the partner's active users, or the partner's business email when it has no active users. They link to the partner workspace and never contain the customer's name, phone, email or venue.

1. On the CatApp-Backend service → **Variables**, set the following, then click **Deploy**:
   ```
   PARTNER_PORTAL_URL=https://catapp-console.catapp7.workers.dev
   PARTNER_ALERT_CHANNELS=email
   ```
   `PARTNER_PORTAL_URL` is where the links in partner emails point; without it they use `CONSOLE_URL`. `PARTNER_ALERT_CHANNELS` lists the channels (only `email` exists today; WhatsApp can be added later). Set it to an empty value to send no partner emails.
2. **Partners only receive these emails once a Resend domain is verified** (step 4 above) and `MAIL_FROM_ADDRESS` uses that domain. With `onboarding@resend.dev`, Resend delivers only to your own Resend account address, so partners get nothing; the in-app notifications in the partner workspace still work.

Emails are sent after the response, so a request never fails because of email. If sending fails, search the service logs for `Partner alert email failed` (the log has the partner id, never the address). Each email is sent at most once per event; the table `partner_alert_log` shows what was sent, skipped or failed.

## Google Maps (location-based partner matching)

The console's place picker loads Google Maps with a **browser key** that the API hands out at
`GET /api/v1/public/config`. That key is public by design, so lock it down in Google Cloud.
A separate **server key** fills in coordinates for older partner data and is never sent to clients.

1. In Google Cloud → **APIs & Services → Library**, enable **Maps JavaScript API**, **Places API (New)** and **Geocoding API**.
2. Under **Credentials**, create two API keys:
   - **Browser key:** application restriction **Websites (HTTP referrers)**, e.g. `https://catapp-console.catapp7.workers.dev/*` (add `http://localhost:4360/*` for local work). API restrictions: Maps JavaScript API and Places API (New).
   - **Server key:** API restriction: Geocoding API only. (An IP restriction doesn't help here because Railway's outgoing IPs change.)
3. On the CatApp-Backend service → **Variables**, set the following, then click **Deploy**:
   ```
   GOOGLE_MAPS_BROWSER_KEY=<browser key>
   GOOGLE_MAPS_SERVER_KEY=<server key>
   ```
   Without `GOOGLE_MAPS_BROWSER_KEY`, `/public/config` returns `googleMapsBrowserKey: null` and the clients fall back to typing the city.
4. Partners and service areas saved before this change only have city names. Add coordinates to them once, from the service's shell (Railway → service → **⋯ → Shell**, or `railway run`):
   ```
   php artisan catapp:geocode-areas          # dry run: lists what it would set and what it couldn't resolve
   php artisan catapp:geocode-areas --apply  # saves it
   ```
   Until an area has coordinates, it matches events by city name only.

The mobile app uses its own key, passed at build time (`--dart-define=GOOGLE_MAPS_APP_KEY=…`). Restrict that key to the Android app (package name + SHA-1) and to Places API (New) and Geocoding API.
