# CatApp backend progress

Milestones are defined in [`BACKEND_DESIGN.md`](BACKEND_DESIGN.md) § 13.

| Milestone | Status |
| --- | --- |
| **M0 — Foundations** | **Done (14 Dec 2026)**; Docker Compose not yet run (see below) |
| **M1 — Catalogue & events** | **Done (15 Dec 2026)** |
| Client integration (console + mobile app) | **Done (16 Dec 2026)** for M1 screens |
| **M2 — Sourcing & offers** | **Done (17 Dec 2026)**, console and app connected and clicked through live on a local backend |
| **M3 — Bookings** | **Done (20 Dec 2026)**, backend only; no money features by decision (see below); clients not yet connected |
| M4 — Comms & notifications | **M4a conversations done (26 Dec 2026)**; **M4b customer notifications and phone alerts built (26 Dec 2026)**, sending needs the Firebase key; tasks, support tickets and staff/partner notification lists not started |
| M5 — Insights & hardening | M5a dashboard and reports done (26 Dec 2026); calendar, search and hardening not started |

## M0 — Foundations

### Verified on 14 Dec 2026 (Windows, native PHP 8.4.28, Composer 2.11, SQLite)

- `composer test`: **82 Pest tests pass** (401 assertions). They cover:
  - console auth flows: MFA enrolment, MFA, replay, expiry, lockout, suspended and invited users, logout, login rate limit;
  - customer OTP flow, token sliding and expiry;
  - guard separation;
  - idempotency;
  - version conflicts (409);
  - OTP rate limits;
  - uploads;
  - request id, append-only audit and the response envelope.
- `composer lint` (Pint) and `composer analyse` (PHPStan/Larastan, level 8) are clean.
- `php artisan migrate:fresh --seed` and `php artisan catapp:create-user` work.
- `openapi.yaml` parses, and every `$ref` resolves. It covers the 18 M0 operations.

### Not verified yet

1. **`docker compose up`.** Docker is not installed on the build machine. The user chose to work natively, so the compose stack (php-fpm, nginx, Postgres 16, Redis, MinIO, Mailpit), the Dockerfile and MinIO signed URLs have not been run.
2. **PostgreSQL: now verified.** Since 14 Dec 2026, local development and the whole suite run on native PostgreSQL 16.16; SQLite is no longer used. The `audit_logs` trigger has its own test.

To check the Docker stack: `docker compose up -d --build`, then `docker compose exec app php artisan migrate --seed` and `docker compose exec app php vendor/bin/pest` with `DB_CONNECTION=pgsql`.

### Decisions made while building M0

These are within the design but were not spelled out in it.

- **TOTP enrolment.** A staff user enrols on their first sign-in: after the password is accepted, the login response includes `mfaEnrollment` (secret and otpauth URI), and the first valid code confirms it. Each code is accepted only once.
  - Admin "reset MFA" (§ 15 #9) comes with user management in M1.
- **Idempotency.** Only successful (2xx) responses are stored. A rejected request is not stored, so the client can correct it and retry with the same key.
  - The same key with a different body gets 422.
  - A repeat while the first request is still running gets 409.
- **Version check.** `If-Unmodified-Since-Version` is optional on `PATCH /auth/me`. `VersionCheck::assert(..., required: true)` returns 428 when the header is missing; drafts and event edits in M1 should use it.
- **OTP limits.** They are counted from `otp_challenges`, so they hold across servers: 30-second resend, 3 per phone per 10 minutes, 10 per phone per day, and 20 per IP per hour (`OTP_PER_IP_HOUR`). Other details:
  - Wrong code → 422; five wrong → 429; expired, used or replaced → 410.
  - A new code retires the older ones.
  - Codes are stored as keyed hashes. Phones are encrypted, with a blind-index hash (`BLIND_INDEX_KEY`).
- **Customer tokens.** Each device has one live token. It expires after 60 days without use (slid forward at most once a day). Setting `devices.revoked_at` kills the device's token immediately.
- **Uploads.** A config table (`catapp.uploads.purposes`) says which surface may upload each purpose and with which visibility. Other rules:
  - The content is sniffed with `finfo`; the client's Content-Type is ignored.
  - In M0, customers and partners can read only files they uploaded; staff can read any file. Linking files to events and bookings, with visibility-based access, comes with those records.
  - ClamAV scanning is not built: files are stored as `scan_status = not_scanned`.
- **Pagination meta** is camelCase (`currentPage`, `perPage`, `total`, `lastPage`), as § 5.2 says. The console needs client change #2 in § 14.
- **Customer payload.** In M0 the `customer` in the verify response is the sign-in identity only (`id`, `phone`, `status`, `createdAt`). The profile fields arrive with M1's `customers` table.
- **MSG91.** Only the `log` SMS driver exists. The MSG91 driver comes with notifications (M4), once the DLT templates are registered.

## M1 — Catalogue & events

### Verified on 15 Dec 2026 (Windows, native PHP 8.4.28, PostgreSQL 16.16)

- **Proof test.** `tests/Feature/Events/EndToEndTest.php` proves the milestone outcome: a customer enquiry submitted from the phone appears in the console, where staff can verify it and assign an executive.
  1. The customer signs in with OTP and creates a draft. Saving it needs `If-Unmodified-Since-Version` (428 without it). Submitting needs an `Idempotency-Key`, and a replay returns the same result.
  2. Staff with `events.view.all` see the event in `GET /admin/events`. They open the workspace, verify requirements and assign an executive.
  3. The customer then sees `under_review` in the app.
- **Checks.**
  - Pest: **382 tests pass** (2627 assertions, about 3 minutes). That is 83 for M0 and the rest for M1, all on PostgreSQL 16.
  - Pint is clean, and PHPStan level 8 reports 0 errors, with no ignores and no baseline.
- **Dev database.** `php artisan migrate` and `php artisan db:seed` were run on it. The dev server answered the public catalogue (13 event types, 16 services) and FAQs (8) with ETag and Cache-Control headers.
- **API contract.** `openapi.yaml` (0.2.0-m1) has 119 operations, matching `php artisan route:list --path=api` one for one. Every `$ref` resolves, and Redocly lint reports 0 errors (11 style warnings).

### What M1 adds

| Module | Surfaces | Highlights |
| --- | --- | --- |
| Catalog | public, admin | Event and service categories. Versioned form schemas: one draft and one published version per key, and published or archived rows are immutable (DB trigger + model guard). `FormAnswerValidator`. Public reads are cached (ETag, 304). |
| Content | public, admin | Home blocks, inspiration and FAQs. `GET /public/files/{id}` redirects to a signed URL, for shared content and portfolio images only. |
| Customers | admin, app | CRM records with encrypted phone and email, blind-index hashes and masking without `customers.contact.view`. Duplicate checks and merge. Linked to the app sign-in by phone hash at OTP verify. `GET/PUT /app/me`. |
| Partners | public, admin, partner, app | Self-registration, verification actions (append-only history), document review, notes, portfolio. The partner's own profile. A customer-safe partner profile in the app. |
| Identity (M0 leftovers) | public, admin | Invitations with an accept flow, user edit and status changes, admin and self-service password reset, MFA reset, role editing, the staff picker. `users.partner_id` FK. `AuthContext.partner`. Suspending a partner or user, or resetting their password or MFA, ends their console sessions (`users.session_generation`). |
| Events | admin, app | Events and service requests, with a port of the console's status derivation, customer status mapping, next action and attention. App: drafts, submit, attachments, alternative dates, cancellation request. Console: list, filters, export, workspace, create on behalf, edit, submit, assign, verify, clarification, notes, escalate, cancel, close, add, edit and cancel services, saved filters. Activity log (append-only), automatic tasks and outbox events are recorded but not delivered until M4. A daily `events:refresh-statuses` runs at 00:05 IST. |

### Decisions made while building M1

The spec's 20 open questions were settled with these defaults. Change any of them before the client integration if the business wants otherwise.

1. **Drafts.** Drafts a customer creates in the app are invisible to staff until submitted.
2. **Status codes.**
   - `/admin` keeps the console's camelCase codes for `EventStatus` and `ServiceRequestStatus`.
   - `/app` uses snake_case customer status codes.
   - Form field `type` values stay camelCase on both.
3. **Tables for M4.** `tasks` and `outbox_events` exist now, with no endpoints and no consumer until M4.
4. **Reference numbers.** They use the IST year: `EVT-2026-0001`, `CUS-…`, `PTN-…`, and `{event}-S{n}` for service requests.
5. **Event question forms.** They are seeded (wedding, birthday, corporate) and edited like any form, by key.
6. **Public images.** They go through `GET /public/files/{id}`, which redirects to a signed URL. There is no public bucket.
7. **FAQs.** The table and admin CRUD exist, although the console has no FAQ screen yet.
8. **Duplicate phone on customer create.** The response is 409. It names the existing customer only when the caller can see that customer.
9. **Merge.** Merging two customers who both have app accounts is refused with 409.
10. **Partner documents after registration.** Use `POST /partner/documents` and `POST /admin/partners/{id}/documents`.
11. **Partners created by staff.** An optional `inviteUser` sends a partner-user invitation.
12. **Budget.** The server returns `budgetLabel` in rupee formatting, with `budgetMin` and `budgetMax`.
13. **App-only event fields.** Staff may edit them through `PATCH /admin/events/{id}`.
14. **Assigning cancelled or closed events.** This is refused with 409.
15. **Activity text for an app submission.** "Submitted by the customer in the mobile app".
16. **New staff notification types.** `event_alternative_dates` and `event_cancellation_requested`, written to the outbox only.
17. **Version on app draft saves.** It is required, so the mobile app must send `If-Unmodified-Since-Version` once integrated.
18. **Phone numbers.** Any valid E.164 number is accepted. Ten digits without a prefix mean +91.
19. **Home content.** `GET /public/content/home` is kept, although the app does not call it yet.
20. **Cancellations.** Staff-cancelled and customer-cancelled events write outbox events (customer type `supportUpdate`). Delivery comes in M4.

Further choices:
- **Invitations and resets.** The invite response is `{user, devInviteToken?}`, and the dev reset and invite tokens are returned only in the `local` environment. "Forgot password" always answers 200.
- **Super admins.** Only a super admin can manage a super admin, and the last active super admin keeps the role.
- **Audit masking.** Phone numbers and emails are masked in customer audit entries.
- **Upload purposes.** The console's purposes `event_category`, `service_category`, `home_content` and `inspiration` are stored as `content_image` (`catapp.uploads.purpose_aliases`). The mobile app's camelCase purpose names are aliased too.
- **Upload links.** Customers can read `customer` and `shared` files linked to their own events, through the Files `LinkedFileAccess` port.

### Not built yet (by design)

- Quotations, proposals, eligibility and partner availability: built in M2 (below). Bookings, payments, settlements and reviews come in M3. Until then, those arrays are empty and the money figures are 0.
- Task endpoints, notification delivery (FCM/SMS/email) and conversations come in M4. Collaborators come later.

## M2 — Sourcing & offers

### Verified on 17 Dec 2026 (Windows, native PHP 8.4.28, PostgreSQL 16.16)

- `php vendor/bin/pest`: **572 passed** (9,418 assertions), including `tests/Feature/Proposals/EndToEndTest.php`: enquiry → staff verify → eligibility → invitations → partner draft + submit → staff approve with pricing → proposal → approve → publish → app lists and accepts → console shows the decision and the app shows `booking_confirmation_pending`.
- PHPStan level 8: no errors. Pint: clean. `openapi.yaml` 0.3.0-m2: 171 operations, Redocly lint 0 errors (8 warnings, all pre-existing).
- Dependencies: Guzzle 7.19.1 and Symfony 7.4.27 / 8.2.2 patch releases; `composer audit` reports no advisories. `ext-bcmath` is now required (money overflow fallback).

### What M2 adds

- **Shared**: `App\Shared\StateMachine` (transitions → 409) and `App\Shared\Money` (quotation and proposal calculators, commission resolution; integer paise, basis points, half-up rounding, golden tests from the console).
- **Sourcing**: partner eligibility, invitations (send, withdraw, follow up, answer questions), overdue list, partner availability (staff + partner), invitation expiry every 5 minutes.
- **Quotations**: partner workspace (overview, requests, drafts, submit, duplicate, withdraw), staff review (review, revision, approve, reject, negotiation notes, negotiated versions), pricing with maker-checker overrides, commission rules CRUD (5 starting rules seeded only into an empty table), daily expiry, superseding competing quotations on acceptance.
- **Proposals**: create, draft, approval (maker-checker, auto-approval under the threshold), publish with an immutable customer snapshot, withdraw, revise, staff-recorded decisions, daily expiry and expiring reminders.
- **App offers**: `GET /app/events/{id}/proposals`, `GET /app/proposals/{id}` (records `viewed`), `POST /app/proposals/{id}/decision` → `{proposal, decision}`. The app never receives partner payable, commission, margin or internal notes (contract test).
- **Events integration**: workspace, lists and app event views show invitations, quotations, proposals and decisions; cancelling an event or service withdraws invitations and releases accepted lines. The console partner detail shows the partner's invitations, submitted quotations and stats.

### Decisions made while building M2

The 16 defaults of the M2 spec were adopted. The ones that shape behaviour:

1. Acceptance records the decision and one `accepted_lines` row per accepted line, with the agreed figures. **No bookings or payments until M3**, which turns those rows into bookings.
2. `If-Unmodified-Since-Version` is optional on partner quotation drafts and proposal drafts (checked when sent); required from M3.
3. Settings live in `config('catapp.sourcing')` with env overrides; no settings table yet.
4. The customer sees the partner's business name, never contact details; `taxIncluded` is not sent to the app.
5. A proposal being revised after publishing shows its last published snapshot as `changes_requested` and refuses decisions with 409. Withdrawn proposals are hidden from the app.
6. The partner's working quotation draft is hidden from staff. No automatic invitation deadline reminders in M2.
7. Version history tables (`quotation_versions`, `quotation_reviews`, `proposal_versions`, `customer_decisions`, invitation follow-ups) are append-only by database trigger.

### Not built yet

- Bookings, payments, invoices, settlements and refunds come in M3. Notification delivery for the outbox events M2 writes comes in M4.

### Client integration for M2 (17 Dec 2026)

- **Console** (`catapp-admin`, API mode): every M2 call was checked against the routes and presenters.
  - Draft saves for partner quotations, proposals and commission rules now send `If-Unmodified-Since-Version`.
  - A recorded acceptance shows "Acceptance recorded; bookings are created in a later release".
  - In API mode the console hides the simulated-decision controls and the "Customer app" channel.
  - Auto-approved proposals show "Approved automatically".
  - The proposal builder no longer fails on the bookings list, which returns 404 until M3.
  - Checks: `ng build` passes for both `development` and `development-api`.
- **Mobile app** (`CatApp`, API mode): each `AppProposal` is shown as one `ConsolidatedProposal` per package.
  - Fields: id `{proposalId}~{packageId}`, `groupId` set to the proposal id, `validUntil` at the end of that day in IST, and extras shown with `priceWithTax`.
  - Status: the snake_case codes are mapped, and the other packages of an accepted proposal show as not selected.
  - Actions: accept and partial acceptance send `packageId`, `lineIds` and `optionalIds`. Decline and request-change use the decision endpoint.
  - Accepting returns no bookings until M3, so the app says the acceptance was recorded.
  - Checks: `flutter analyze` is clean and `flutter test` passes 98. The adapter was also run on real JSON from `EndToEndTest`: totals, status, accepted lines and the IST deadline all match.
- **Live click-through (17 Dec 2026, local backend + console on :4360 + app repositories over HTTP):**
  - Steps covered:
    - The app signs in with an OTP, then submits a Kochi wedding needing catering (EVT-2026-0007).
    - Staff assign an executive and verify the requirements. The eligible partners list shows the caterer, and staff invite them.
    - The partner accepts, saves a draft (autosave PUT with version: 200) and submits ₹1,06,200.
    - Staff approve. The 10% rule gives ₹1,16,820, and staff confirm that price.
    - A proposal is created, edited (draft PUT with version: 200), auto-approved ("Approved automatically") and published.
    - The app lists the one package (advance ₹35,046, valid to 31 Dec IST), opens it and accepts. The event becomes `bookingConfirmationPending`.
    - The console's Customer decision tab shows "Accepted · Mobile app".
  - Two console bugs were found and fixed:
    - The partner overview stayed on its skeleton because `/partner/bookings` returns 404 until M3. It now treats bookings as empty.
    - The quotation review crashed (`toFixed` of undefined) when the API omitted the partner's `rating`. That also left the approve dialog empty. Rating and response rate are now optional, and the response rate is shown as the percent the API sends, no longer ×100.
- **Known gaps:**
  - The app can't select optional extras yet.
  - An offer being revised still shows Accept, and the backend's 409 message explains it.
  - Decline applies to the whole proposal, and the dialog says so.
  - Collaborators can't request changes, because decisions are owner-only.

## M3 — Bookings (20 Dec 2026)

### Owner decisions (20 Dec 2026)

- **No money in the system.** Payments are not taken through CatApp: no payment schedule, proofs, receipts, invoices, partner settlements, commission ledger or refunds. Customers and partners are paid outside the system. (BACKEND_DESIGN §§ 6.5 money tables and § 10 are deferred; the `payments.*`, `invoices.*`, `settlements.*`, `refunds.*` permission keys stay defined but unused.)
- A booking is confirmed by staff after the partner confirms availability; there is no advance step (`customer_payment_pending` is gone).
- Customer change and cancellation requests are reviewed by staff, who reply to the customer.
- A partner who doesn't answer gets a task and reminder only; nothing escalates automatically.
- The app hides its payment screens; bookings always return `payments: []`.

### Built

- New module `app/Modules/Bookings`: tables `bookings`, `booking_revisions` (append-only), `booking_change_requests` (one open per booking), `reviews` (one per booking).
- Accepting a proposal creates one booking per accepted line (`BKG-YYYY-NNNN`) in the same transaction; existing M2 accepted lines are converted by the `2026_12_20_100090` backfill migration, and their `confirm-booking` tasks are re-keyed to the booking.
- **Staff (`/admin`)**: list and detail; ask partner, record partner answer, confirm (capacity conflict needs an override reason), status (preparation, in progress, completed, disputed), reschedule, replace partner, scope change, cancellation request and decision (approval releases the accepted line), feedback; change-request list, start review, decision. `partnerPayable` and `margin` only with `internal.finance.view`. `If-Unmodified-Since-Version` is required on every booking write.
- **Partner (`/partner`)**: bookings list (upcoming/past/all) and redacted detail, confirm availability, progress and completion report, schedule-change request; availability refuses blocking a day or lowering capacity below its bookings and lists bookings; overview shows upcoming bookings. Partners never see the customer, the margin or (before confirmation) the exact location.
- **Customer (`/app`)**: event bookings, booking detail, change and cancellation requests, review (get and create/update; a customer review replaces staff feedback). The decision response adds `bookings[]`. No partner phone. Event cancellation with active bookings opens a staff task instead of cancelling.
- Event, customer and partner pages carry real bookings; partner ratings come from reviews; eligibility counts each partner's capacity-holding bookings.
- Customer outbox rows: `bookingConfirmed`, `bookingChanged`, `serviceCompleted`, `reviewRequest` (delivery in M4).
- Spec, rules digest and decisions: the M3_SPEC / M3_RULES_DIGEST notes used for the build (shared session notes, not in the repo).

### Verified (20 Dec 2026)

- Pest `--parallel`: 791 passed. PHPStan (whole project): no errors. Pint: clean. `openapi.yaml` (`0.4.0-m3`) lints with Redocly: 0 errors, and every `api/v1` route is documented.

### Not built yet

- Console and mobile app are not yet connected to the M3 endpoints (console: booking pages, change-request review; app: bookings, change requests, reviews, hiding payment screens).
- No conversation messages for change requests (messaging is M4); requests show as staff tasks, notifications and activity.
- No `review_photo` upload purpose yet; review photos accept the customer's own customer-visible uploads.
- No support phone setting, so the partner's coordinator shows a name only.

## M3b — Direct quotations & partner alerts (21 Dec 2026)

### Built

- **Customer-visible quotations.** A quotation is shown in the app when it is approved at its current version, has an active customer price with no pricing pending, is in date, is not hidden by staff, and its service and event are open and unbooked (`CustomerVisibility`). Columns `customer_hidden_at/_by_id/_reason` and `customer_first_shown_at` on `quotations`; already-approved quotations were backfilled as shown (no retroactive emails).
- **Customer (`/app`)**: `GET service-requests/{id}/quotations`, `GET quotations/{id}`, `POST quotations/{id}/accept` (Idempotency-Key required; `version` must match, optional extras). Accepting creates an accepted line and a booking with `source = quotation` (proposal and decision columns are now nullable), asks the partner to confirm, supersedes the other quotations for the service, and tells the executive. The app only sees the customer price; never partner payable, commission, margin, pricing reasons, internal notes or partner contact (contract test). Event summaries count visible quotations and add "Compare {n} quotation(s) for {service}".
- **Staff (`/admin`)**: `POST quotations/{id}/customer-visibility` (hide with a reason / show again; `quotations.review` or `quotations.approve`); quotation list rows carry `customerVisible`, detail carries `customerVisibility` and `acceptedByCustomer`; bookings carry `source`.
- **Partner alerts by email** (`app/Shared/Alerts`): new quotation request, quotation shown to the customer, not selected, please confirm booking, booking confirmed, booking updated. Sent after commit and after the response, deduplicated in `partner_alert_log`, never containing the customer's name, phone, email or venue. `PARTNER_PORTAL_URL` and `PARTNER_ALERT_CHANNELS` (only `email` today) configure them; partners only receive them once a Resend domain is verified.
- No new permissions.

## M4a — Conversations (26 Dec 2026)

- New module `app/Modules/Comms`: customer ↔ CatApp and partner ↔ CatApp chat. Customers and partners never share a conversation.
- One conversation per submitted event, one general one per customer, and one per partner + event + service request (`conversations.thread_key` is unique, so racing requests get the same one).
- Staff need `comms.view` and see all with `events.view.all`, else their own events, what is assigned to them, and general customer chats nobody has taken. The conversation follows the event's executive when the event is reassigned.
- Unread counts and "read" come from a last-read number per side. Internal notes, call logs and records of WhatsApp messages or emails sent elsewhere never reach the app or the partner portal.
- Clients poll. **No push, SMS, WhatsApp or email is sent**; `message` outbox rows are recorded only.
- Files: the sender's own `message_attachment` uploads; readable only by the people in that conversation.
- Not built: support tickets, tasks, notification delivery, retention cleanup.

## M4b — Customer notifications and phone alerts (26 Dec 2026)

- New module `app/Modules/Notifications`. `GET /app/notifications`, `POST /app/notifications/{id}/read`, `POST /app/notifications/read-all` serve the `outbox_events` customer rows. Rows from before this change start as read.
- Phone alerts go through Firebase Cloud Messaging (HTTP v1) after commit and after the response, so no worker is needed. Off until `FIREBASE_SERVICE_ACCOUNT` is set; see `docs/PHONE_ALERTS.md`.
- `devices.fcm_token` holds the Firebase installation id. It is cleared on sign-out and when Firebase says the app is gone; signed-out devices get nothing.
- The customer's notification switches are respected. Text staff typed freely (messages, questions, reasons) is never put in the alert, only in the app.
- New: the customer is told the first time a quotation becomes visible to them (`quotation-visible:{id}`).
- At most once: an alert Firebase does not accept is logged and not retried later (one immediate retry on a 5xx).
- Not verified: a real send to a real phone (no Firebase project yet).

## M5a — Dashboard and reports (26 Dec 2026)

- New read-only module `app/Modules/Insights`: `GET /admin/dashboard` (`dashboard.view`) and `GET /admin/reports/{events|quotations|care|partners|finance}` (`reports.view`; finance also `reports.finance`). No tables or permissions were added.
- Everything is limited to the events the caller can see. Periods are whole IST days. A dashboard count with a link equals the total of the list it opens (tested).
- Finance is booking value only; revenue and margin need `internal.finance.view`. There are no payment figures (owner decision, 20 Dec).
- Left out because the records do not exist yet: unread messages, support tickets (M4). Search and the calendar are still to come in M5.
- `GET /admin/quotation-requests/overdue` also takes `serviceCategoryId`.

## Opt-in: Super Admin without MFA (16 Dec 2026)

At the owner's request, `MFA_SKIP_SUPER_ADMIN=true` (config `catapp.mfa.skip_super_admin`, off by default) lets a Super Admin who has not enrolled TOTP sign in with the password alone. This is an exception to § 15 #9. Each such sign-in writes `auth.mfa_skipped` to the audit log. Other staff, and enrolled Super Admins, still need a code. Since 22 Dec 2026 the same setting also covers executives whose only role is `customer_care`. Covered by `tests/Feature/Identity/MfaSkipSuperAdminTest.php`. Remove the variable before real customers use the system.

## Client integration (16 Dec 2026)

Both clients can now run against this API. Each keeps its mock as the default, and the screens for later milestones show "not available yet" against the API.

### Console (`catapp-admin`)

- **Run it:** `npm run start:api` serves http://localhost:4360. Its dev proxy sends `/api` and `/sanctum` to http://127.0.0.1:8000. Plain `npm start` stays on the mock.
- **What changed:**
  - `http-repositories.ts` now uses the `/admin`, `/partner`, `/public` and `/auth` paths, reads camelCase `meta`, and sends `If-Unmodified-Since-Version` from the integer `version` and an `Idempotency-Key` on creates.
  - Sign-in uses the Sanctum cookie with the `X-XSRF-TOKEN` header, and includes the TOTP enrolment panel.
  - Phone numbers are shown in E.164.
  - The workspace shows the app-only event fields.
  - Category and inspiration screens have the new fields.
- **Verified:**
  - A live script run against the API passed all 42 checks. It covered sign-in with MFA, every main screen's reads, and writes with the version and idempotency headers (428 without the version, 409 when it is stale).
  - Both the mock and API configurations build. `tsc` is clean.
  - Unit tests: 34 of 35 pass. The one failure is an older mock-only test.
  - The partner workspace was not live-tested, because the dev database has no partner user.
- **Not done (spec C9):** screens for admin MFA reset, FAQ management, partner document upload after registration, and resending an invitation. The endpoints exist.
- **Fixed in the backend on 16 Dec:**
  - M0 had excluded `XSRF-TOKEN` from cookie encryption, so the standard `X-XSRF-TOKEN` header failed with 419. The exclusion is removed, so the cookie is now encrypted as Laravel expects.
  - Checked live: a write without the token gets 419, and one with the header passes.

### Mobile app (`CatApp`)

- **Run it:** `flutter run --dart-define=CATAPP_USE_MOCK=false --dart-define=CATAPP_API_BASE_URL=http://<host>:8000/api/v1`. The CatApp README covers using a physical phone, through `adb reverse tcp:8000 tcp:8000` or the PC's LAN address.
- **What changed:**
  - `api_repositories.dart` now uses the `/public` and `/app` paths and camelCase bodies.
  - OTP sign-in gives a 60-day device token; there is no refresh token.
  - `api_wire.dart` maps the snake_case status codes.
  - Draft saves send the event `version`. A 409 reloads the draft.
  - Submit sends an `Idempotency-Key`.
  - Errors: a 401 ends the session; 422 errors appear on the fields; 410 and 429 (with Retry-After) are handled.
  - Files open through signed URLs.
- **Verified:**
  - `flutter analyze` is clean, and `flutter test` passes 84 tests.
  - The opt-in `test/live_api_test.dart` passed all 6 groups against this API on port 8000. It covers OTP sign-in, the profile, the catalogue, a draft with an upload, saving with the version header (409 when stale), submit with a replay, list, detail and activity, alternative dates, delete and cancel, and logout.
- **Not done:**
  - Push registration, because the app has no FCM code yet.
  - ETag caching of the public catalogue.
  - The iOS ATS exception for plain-http dev servers.
  - The app has not been run on a device against the API yet.

### Before production

- **Console hosting.** Cookie sign-in needs the console and the API on one site: serve them under one domain through a reverse proxy, or set `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS` and CORS for the real domains.
- **Dev data.** The dev database holds integration-check data:
  - two suspended `console-check-…@example.test` admins;
  - test events (EVT-2026-…);
  - test customers with `98765…` phone numbers.

  A `php artisan migrate:fresh --seed` clears all of it, and also your `admin@catapp.local` user.
