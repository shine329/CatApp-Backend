# CatApp backend

One Laravel 12 (PHP 8.4) API serving the **CatApp customer app** (Flutter, `../CatApp`) and the **CatApp Console** (Angular, `../catapp-admin`: staff and partner workspaces).

- Design: [`docs/BACKEND_DESIGN.md`](docs/BACKEND_DESIGN.md) (approved 14 Dec 2026).
- Progress: [`docs/PROGRESS.md`](docs/PROGRESS.md).
- API contract: [`openapi.yaml`](openapi.yaml) (OpenAPI 3.1).

## Run it natively (PHP 8.4 + Composer + PostgreSQL 16, no Docker)

This is how M0 and M1 were built and tested. It uses PostgreSQL 16, the database session driver, uploads on the local private disk, OTP codes written to a log file, and mail written to the log.

Create the database user and databases once (as the `postgres` superuser):

```powershell
psql -U postgres -h 127.0.0.1 -c "CREATE ROLE catapp LOGIN PASSWORD 'catapp' CREATEDB;"
psql -U postgres -h 127.0.0.1 -c "CREATE DATABASE catapp OWNER catapp;"
psql -U postgres -h 127.0.0.1 -c "CREATE DATABASE catapp_test OWNER catapp;"
```

```powershell
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan catapp:create-user you@example.com "Your Name" --role=super_admin
php artisan serve
```

- `db:seed` creates the six default roles and the reference catalogue and content (event types, services, published question forms, home blocks, inspiration, FAQs). The backend has no demo accounts: use `catapp:create-user`, which prints a generated password.
- On the first console sign-in a staff user gets a TOTP secret (`mfaEnrollment` in the login response), which they add to an authenticator app.
- Customer OTP codes go to `storage/logs/sms.log` (`SMS_DRIVER=log`).

PHP needs these extensions: `intl`, `mbstring`, `openssl`, `pdo_pgsql`, `fileinfo`, `curl`, `zip`, `gd` and `bcmath`. `CONSOLE_URL` in `.env` is the console address used in invitation and password-reset links.

## Run it with Docker Compose

The compose file starts php-fpm, nginx (http://localhost:8000), Postgres 16, Redis, MinIO (console at http://localhost:9001) and Mailpit (http://localhost:8025).

```powershell
copy .env.docker.example .env
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
```

> The Docker stack is written but **has not been run yet**: Docker is not installed on the machine where M0 and M1 were built. See `docs/PROGRESS.md`.

## Checks

```powershell
composer test      # Pest
composer lint      # Pint (--test)
composer analyse   # PHPStan / Larastan, level 8
```

Tests run on PostgreSQL 16, against the `catapp_test` database (`phpunit.xml`; override with `DB_DATABASE`). The CI workflow (`.github/workflows/ci.yml`) runs them on a Postgres 16 service, lints `openapi.yaml` and builds the PHP image.

List the live routes with `php artisan route:list --path=api`; `openapi.yaml` documents each one.

## What M0 covers

| Area | Where |
| --- | --- |
| Modular layout (`app/Modules/*`, `app/Shared/*`) | Identity, Audit and Files modules. Each keeps its own `Database/Migrations`. |
| Envelope `{data}` / `{data, meta}` with camelCase meta | `app/Shared/Http/Responses/ApiResponse.php` |
| Laravel error body, JSON on every `/api/*` route | `bootstrap/app.php` |
| `Idempotency-Key` with the `idempotency_keys` table (24 h) | `app/Shared/Http/Middleware/EnsureIdempotency.php` |
| `If-Unmodified-Since-Version`, 409 with `currentVersion` | `app/Shared/Http/Concurrency/VersionCheck.php`, `HasVersion` trait |
| `X-Request-Id` (echoed, logged, stored on audit rows) | `app/Shared/Http/Middleware/AssignRequestId.php` |
| Staff and partner users, roles, role permissions, user roles, extra permissions (51 keys, 6 default roles from the console) | `app/Modules/Identity` (`Domain/Permissions.php`) |
| Console sign-in: Sanctum SPA cookie session at `/api/v1/auth/login|logout|me`, TOTP MFA mandatory for staff at `/auth/mfa/verify` | `Identity/Http/Console`, `Actions/AttemptConsoleLogin`, `VerifyConsoleMfa` |
| Customer phone OTP at `/public/auth/otp` and `/otp/verify`, issuing a device-bound token with a 60-day sliding expiry | `Actions/RequestCustomerOtp`, `VerifyCustomerOtp` |
| `SmsGateway` interface with a `log` driver | `Identity/Sms` |
| `POST /app/devices` (FCM token) | `Actions/RegisterDevice` |
| Guards `customer` (bearer), `staff` and `partner` (session), each refused on the others' routes | `config/auth.php`, `routes/api.php` |
| Permission middleware (any-of) | `Identity/Http/Middleware/RequirePermission.php` |
| Append-only `audit_logs` (model guard, plus a Postgres trigger) and the `Audit::record()` helper | `app/Modules/Audit` |
| `POST /{app,admin,partner,public}/uploads` and `GET /{surface}/files/{id}` → 5-minute signed URL | `app/Modules/Files`, rules in `config/catapp.php` |

## What M1 covers

| Module | What it serves |
| --- | --- |
| `app/Modules/Catalog` | Event and service categories and versioned question forms (published versions are immutable). Public catalogue reads are cached with ETag. |
| `app/Modules/Content` | Home blocks, inspiration and FAQs, plus public images through `/public/files/{id}`. |
| `app/Modules/Customers` | CRM customers (encrypted contacts, masking, duplicates, merge), linked to app sign-ins by phone, and `/app/me`. |
| `app/Modules/Partners` | Partner registration, verification, documents, portfolio, the partner workspace profile, and partner profiles in the app. |
| `app/Modules/Identity` (additions) | Staff invitations, password reset, MFA reset, role editing, user status. Suspending a user or partner ends their sessions. |
| `app/Modules/Events` | Events and service requests: app drafts and submit, console list, workspace, verify and assign, status derivation, the activity log, automatic tasks and the outbox (delivered in M4). |

The proof of the milestone is `tests/Feature/Events/EndToEndTest.php`: a phone enquiry reaches the console, where staff verify and assign it. Defaults chosen for open questions are listed in `docs/PROGRESS.md`.

## Layout

```
app/Modules/Identity   users, roles, permissions, MFA, customer OTP, devices, tokens
app/Modules/Audit      audit_logs + Audit::record()
app/Modules/Files      attachments, uploads, signed downloads
app/Modules/Catalog    categories, form schemas, answer validation
app/Modules/Content    home blocks, inspiration, FAQs, public images
app/Modules/Customers  CRM customers, app profile
app/Modules/Partners   service partners, verification, partner workspace
app/Modules/Events     events, service requests, activity, tasks, outbox
app/Shared             HTTP plumbing (envelope, idempotency, versions, request id), BlindIndex
config/catapp.php      OTP limits, token TTL, upload types/purposes/visibilities
routes/api.php         M0 routes; each module adds its own routes.php
tests/Feature          M0 plumbing tests, plus one folder per M1 module
```
