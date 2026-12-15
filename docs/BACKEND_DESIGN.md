# CatApp backend design

One backend for the **CatApp customer mobile app** (Flutter, `../CatApp`) and the **CatApp Console** (Angular, `../catapp-admin`: staff workspace + partner workspace).

> **Status: design approved 14 Dec 2026 (defaults in § 15 accepted).** No backend code exists yet. Both apps run on their own mocks today and exchange no data. The console's in-browser mock (`catapp-admin/src/app/data/mock/server/*.ts`) is the reference for business rules; the mobile mock (`CatApp/lib/data/mock/mock_backend.dart`) is the reference for customer-app behaviour. Where this design changes an existing client contract, the change is listed in § 14.

Related documents: `catapp-admin/docs/API_CONTRACT.md`, `DATA_MODELS.md`, `ROLE_PERMISSION_MATRIX.md`, `BUSINESS_WORKFLOWS.md`, `MOBILE_APP_INTEGRATION.md`; `CatApp/docs/API_CONTRACT.md`.

---

## 1. Goals and non-goals

**Goals**

1. One source of truth for events, offers, bookings and money, shared by customers, staff and partners.
2. The server computes and stores every money figure. Clients display; they never calculate stored totals.
3. Three audiences, three API surfaces, three sets of response shapes. A customer can never receive partner prices, commission, internal notes or partner quotations, because the customer surface has no code path that serialises them.
4. Every state change goes through one server-side state machine, is audited, and is safe to retry (idempotency keys, optimistic concurrency).
5. Notifications are real: in-app, push (FCM), SMS and later WhatsApp, with consent and de-duplication.

**Non-goals for v1**

- Moving money. v1 records payments, verifies proofs and records settlements/refunds made outside the system (as both apps already assume). Online payment collection is v2 (§ 10).
- Real-time sockets. v1 uses polling plus push data messages (§ 9.4).
- Multi-tenant / white-label, multi-currency, languages other than English (content model is ready for `ml`/`hi`, § 6.2).

---

## 2. Decisions at a glance

| Area | Decision | Why |
| --- | --- | --- |
| Framework | **Laravel 12 (PHP 8.4)**, modular monolith | Already assumed by the console (Sanctum, XSRF, Laravel paginator, error body). One deployable is right for this team size. |
| Database | **PostgreSQL 16** | JSONB for form answers and quotation content, partial indexes for queues, strong constraints. (MySQL 8 works if hosting requires it; nothing below depends on Postgres-only features except partial indexes, which have workarounds.) |
| Cache / queues | **Redis** + Laravel Horizon | Queues for notifications, PDFs, scans; rate limits; locks. |
| Files | **S3-compatible private bucket** (AWS S3 `ap-south-1`), pre-signed URLs, ClamAV scan | No public files except published content images (served via CDN). |
| Auth – console | **Sanctum SPA cookie session** + XSRF; email + password; **TOTP MFA** for staff | Matches `HttpAuthRepository` and `app.config.ts`. No token in browser storage. |
| Auth – mobile | **Phone OTP → Sanctum personal access token** (device-bound, 60-day sliding expiry, revocable) | Matches `/auth/otp`, `/auth/otp/verify`, `Authorization: Bearer`. |
| SMS / OTP | **MSG91** (DLT-registered templates) behind a `SmsGateway` interface | Indian DLT rules; swappable. |
| Push | **Firebase Cloud Messaging** | Flutter standard; Android + iOS. |
| Email | Amazon SES | Staff invites, password resets, receipts. |
| API style | REST, JSON, **camelCase**, `/api/v1/{surface}/…` | See § 5. |
| Spec | **OpenAPI 3.1** file in this repo is the contract; both clients are tested against it | Ends the two drifting `API_CONTRACT.md` files. |
| Hosting | AWS `ap-south-1` (Mumbai): ECS Fargate (web + worker + scheduler), RDS Postgres, ElastiCache Redis, S3 + CloudFront | Data stays in India (DPDP Act); managed services. Laravel Forge on EC2 is an acceptable cheaper start. |
| Observability | Sentry (errors), CloudWatch logs (structured JSON, PII-scrubbed), health endpoint | |

---

## 3. System overview

```mermaid
flowchart LR
  subgraph Clients
    APP[CatApp mobile<br/>Flutter · customers]
    CON[CatApp Console<br/>Angular · staff]
    PWS[Partner workspace<br/>same Angular app · partners]
  end

  subgraph Edge
    CF[CloudFront / ALB<br/>TLS · WAF · rate limits]
  end

  subgraph API[Laravel API · one codebase]
    direction TB
    S1[/api/v1/app/*<br/>Bearer token · customer guard/]
    S2[/api/v1/admin/*<br/>Session cookie · staff guard/]
    S3[/api/v1/partner/*<br/>Session cookie · partner guard/]
    S4[/api/v1/public/*<br/>no auth · throttled/]
    DOM[Domain modules<br/>Actions · Policies · State machines · Money]
    S1 & S2 & S3 & S4 --> DOM
  end

  subgraph Workers
    Q[Queue workers · Horizon]
    SCH[Scheduler<br/>overdue · expiry · reminders]
  end

  DB[(PostgreSQL)]
  R[(Redis)]
  S3B[(S3 private bucket)]
  EXT[MSG91 SMS · FCM push · SES email<br/>later: WhatsApp, Razorpay]

  APP & CON & PWS --> CF --> API
  DOM --> DB & R & S3B
  DOM -- outbox --> Q --> EXT
  SCH --> DOM
```

The console's staff and partner workspaces are one Angular app but two API surfaces with two guards. The mobile app talks only to `/app/*` and `/public/*`.

---

## 4. Code structure (modular monolith)

Each module mirrors a file in the console mock server, so the reference rules port one-to-one.

```
app/
  Modules/
    Identity/      users, roles, permissions, sessions, OTP, MFA, devices      ← server/admin.ts, core.ts
    Catalog/       event & service categories, form schemas, content            ← catalog (mock-repositories)
    Customers/     customers, addresses, notes, merge, collaborators            ← server/people.ts
    Partners/      partners, documents, verification, availability, portfolio  ← server/people.ts
    Events/        events, service requests, invitations, activity             ← server/events.ts
    Quotations/    quotations, versions, review, pricing decisions             ← server/quotations.ts
    Proposals/     proposals, versions, packages, customer decisions           ← server/proposals.ts
    Bookings/      bookings, revisions, change requests, reviews               ← server/bookings.ts
    Finance/       payments, proofs, invoices, settlements, commissions, refunds ← server/finance.ts
    Comms/         conversations, messages, templates                          ← server/ops.ts
    Operations/    tasks, support tickets, saved filters                       ← server/ops.ts
    Notifications/ notifications, preferences, devices, outbox, channels
    Planning/      checklist, expenses, milestones, favourites (app-only)
    Insights/      dashboard, reports, search, calendar                        ← server/insights.ts
    Audit/         audit log, activity feed
  Shared/
    Money/         Minor (int paise), Bp (basis points), rounding, tax
    StateMachine/  transition tables + guard
    Http/          idempotency, version check, envelope, error mapper
```

Inside a module:

| Folder | Holds | Rule |
| --- | --- | --- |
| `Models/` | Eloquent models | No business logic beyond casts and relations |
| `Actions/` | One class per use case (`PublishProposal`, `VerifyPayment`) | The **only** place state changes. Runs in a DB transaction, checks policy, applies state machine, writes audit + activity, records outbox events. |
| `Policies/` | Record-level access (`canSeeEvent`, partner scoping) | Shared by all surfaces |
| `Http/Admin`, `Http/Partner`, `Http/App` | Controllers + **Resources per surface** | A controller only validates, calls an Action, returns a Resource. `App` resources are built from an allow-list; there is no "hide these fields" logic. |
| `Domain/` | Pure PHP: calculators, status derivation | Ported from `core/domain/*.ts`; covered by shared golden tests (§ 12) |

---

## 5. API surfaces and conventions

### 5.1 Surfaces

| Prefix | Who | Auth | Guard | Notes |
| --- | --- | --- | --- | --- |
| `/api/v1/public` | Anyone | none | — | Catalogue, published content, partner applications, OTP request, password reset, invitations. Throttled per IP. |
| `/api/v1/app` | Customers (mobile) | `Authorization: Bearer` | `customer` | Customer DTOs only. Event access via owner/collaborator role. |
| `/api/v1/admin` | Staff | Session cookie + `X-XSRF-TOKEN` | `staff` | Permission checks per route + record policies, as in `ROLE_PERMISSION_MATRIX.md`. |
| `/api/v1/partner` | Partner users | Session cookie + `X-XSRF-TOKEN` | `partner` | Always scoped to the signed-in partner; other partners' records → 404. |
| `/sanctum/csrf-cookie`, `/api/v1/auth/*` | Console users | — | — | Login, MFA, logout, `me`. |
| `/api/v1/webhooks/*` | Providers | signature | — | MSG91 delivery reports, FCM, (v2) Razorpay. |

A token from the `customer` guard is rejected by `staff`/`partner` routes and vice versa; the guards use different tables (`customer_accounts` vs `users`), so there is no role confusion by design.

### 5.2 Conventions (both clients)

- JSON **camelCase** both ways. Enum values are stable **snake_case codes** (`under_review`, `verification_pending`); each client maps codes to its own enum names.
- Money: integer **paise** (`Minor`). Percentages: **basis points**. Rounding: half-up, done only on the server.
- Dates: `IsoDate` = IST calendar date `yyyy-MM-dd`; instants: UTC ISO-8601. Times `HH:mm`.
- Envelope: `{ "data": … }`; paginated `{ "data": [], "meta": { "currentPage", "perPage", "total" } }`. (Laravel paginator keys are renamed to camelCase in one place; the console's `Api.page` reads both during migration.)
- Errors: Laravel body `{ "message", "errors": { field: [..] } }` with the status table already shared by both apps (401, 403, 404-for-not-visible, 409, 410, 422, 429, 503).
- `Idempotency-Key` on every create/submit/accept/publish/send. Stored 24 h per (actor, route, key); a repeat returns the stored response.
- `If-Unmodified-Since-Version` (= record `version` integer, not `updatedAt`) on drafts and event edits; mismatch → 409.
- Request IDs: `X-Request-Id` echoed and logged.

### 5.3 Customer (`/app`) endpoint map

Built from the mobile `API_CONTRACT.md`, reconciled with the console's rules (§ 14 lists what changes in the app).

| Area | Endpoints |
| --- | --- |
| Auth | `POST /public/auth/otp`, `POST /public/auth/otp/verify` → `{ token, expiresAt, customer, isNewCustomer }`, `POST /app/auth/logout`, `POST /app/devices` (FCM token), `DELETE /app/devices/{id}` |
| Profile | `GET/PUT /app/me`, `POST /app/me/deletion-request`, `GET/PUT /app/me/consents` |
| Catalogue | `GET /public/catalog/event-categories`, `/service-categories`, `/form-schemas` (map of latest published per id), `GET /public/content/home`, `/public/content/inspiration` |
| Events | `GET /app/events`, `GET /app/events/{id}`, `POST /app/events` (draft), `PATCH /app/events/{id}` (draft only), `POST /app/events/{id}/submit`, `DELETE /app/events/{id}` (draft only), `POST /app/events/{id}/cancellation-request`, `POST /app/events/{id}/alternative-dates`, `GET /app/events/{id}/activity` (non-internal only), `GET /app/events/{id}/milestones`, `POST /app/events/{id}/inspiration` (attach saved inspiration), `POST /app/service-requests/{id}/alternative-partner` `{ reason }` (creates a staff task; the customer never picks a partner directly) |
| Offers | `GET /app/events/{id}/proposals`, `GET /app/proposals/{id}`, `POST /app/proposals/{id}/decision` `{ kind: accept\|partial\|decline\|clarify\|modify, packageId, lineIds[], optionalIds[], message }` |
| Bookings | `GET /app/events/{id}/bookings`, `GET /app/bookings/{id}`, `POST /app/bookings/{id}/change-requests`, `PUT /app/bookings/{id}/review` |
| Payments | `GET /app/bookings/{id}/payments`, `POST /app/payments/{id}/proofs` `{ attachmentId, amount, method, reference?, note? }` |
| Messages | `GET /app/conversations`, `GET /app/conversations/{id}/messages?before=`, `POST /app/conversations/{id}/messages`, `POST /app/conversations/{id}/read`, `GET /app/events/{id}/conversation` |
| Support | `GET/POST /app/support/requests`, `GET /public/support/faqs` |
| Collaboration | `GET /app/events/{id}/collaborators`, `POST /app/events/{id}/invitations`, `DELETE /app/invitations/{id}`, `PATCH/DELETE /app/collaborators/{id}`, `GET /app/me/invitations`, `POST /app/invitations/accept`, `POST /app/invitations/{id}/decline` |
| Planning | checklist, expenses, favourites, collections (as in the mobile contract, under `/app`) |
| Notifications | `GET /app/notifications`, `POST /app/notifications/{id}/read`, `/read-all`, `GET/PUT /app/notifications/preferences` |
| Uploads | `POST /app/uploads` (multipart; `purpose`), `GET /app/files/{id}` → 302 to a 5-minute signed URL |
| Partners | `GET /app/partners/{id}` — public-safe profile only (name, rating, reviews, portfolio, description) |

### 5.4 Console (`/admin`, `/partner`) endpoint map

Exactly the endpoints in `catapp-admin/docs/API_CONTRACT.md`, moved under `/admin` (staff) and `/partner` (partner workspace), with the public ones under `/public`. No payload changes except § 14.

---

## 6. Data model

PostgreSQL, `snake_case` columns, `ulid` primary keys (sortable, safe in URLs; human references like `EVT-2026-0044` are separate unique columns from per-year sequences). Every table has `created_at`, `updated_at`; mutable aggregates have `version int` for optimistic locking. Money columns are `bigint` paise; rates `int` basis points.

### 6.1 Identity and people

| Table | Key columns | Notes |
| --- | --- | --- |
| `users` | email, password_hash, name, title, status, mfa_secret (encrypted), workspace (`internal`\|`partner`), partner_id? | Staff and partner logins |
| `roles`, `role_permissions`, `user_roles`, `user_extra_permissions` | | Permission keys from `permissions.ts`; roles editable; partner roles may hold only `partner.portal` |
| `customer_accounts` | phone_e164 (encrypted) + phone_hash (unique blind index), status, last_login_at | Mobile sign-in identity |
| `customers` | account_id?, name, phone (enc) + hash, email (enc) + hash, city, lead_source, status, assigned_executive_id | CRM record; may exist before the customer installs the app (staff-created). Linking on first OTP sign-in by phone hash. |
| `customer_addresses`, `internal_notes` (polymorphic) | | |
| `personal_access_tokens` | Sanctum, plus `device_id`, `expires_at`, `last_used_at` | |
| `devices` | owner (customer/user), platform, fcm_token, app_version, last_seen_at | Push targets |
| `otp_challenges` | phone_hash, code_hash, attempts, expires_at, resend_at, ip | 5 attempts, 5-min expiry, 30-s resend, per-phone and per-IP limits |
| `consents` | customer_id, purpose (`whatsapp`, `marketing`, `sms`), granted_at, withdrawn_at, source | DPDP evidence |
| `service_partners` | business_name, verification_status, account_status, city, service_areas jsonb, rating_avg, rating_count, daily_capacity, bank_details (enc) | |
| `partner_documents`, `partner_services`, `partner_portfolio`, `partner_availability`, `commission_agreements` | | |
| `reviews` | booking_id unique, rating, text, status (published/hidden) | |

### 6.2 Catalogue and content

`event_categories`, `service_categories` (parent_id, form_schema_id), `event_category_services`, `form_schemas` (schema_key, version, status draft/published/archived, fields jsonb; **published rows immutable** — enforced by trigger), `inspiration_items`, `home_content_blocks`, `faqs`. Text columns that customers see are `jsonb` `{ "en": "…" }` so `ml`/`hi` can be added without migrations.

### 6.3 Events and sourcing

| Table | Notes |
| --- | --- |
| `events` | reference, customer_id, name, category_id, custom_category_name?, date?, date_flexible, date_undecided, alternative_dates jsonb, start/end time, guest_count, location, location_undecided, venue_kind, venue_name, venue_address, setting, description, budget_min/max, preferences jsonb, category_answers jsonb, other_services_note, needs_service_help, lead_source, priority, assigned_executive_id, customer_visible_notes, **status_internal** (derived, stored), **status_customer** (derived, stored), submitted_at, cancelled_at, version |
| `event_collaborators`, `event_invitations` | role owner/collaborator/viewer; 6-char code, 7-day expiry |
| `service_requests` | event_id, service_category_id, form_schema_id + version, answers jsonb, notes, status (derived, stored), clarification_open |
| `requirement_revisions` | append-only history of answers |
| `quotation_requests` (invitations) | service_request_id, partner_id, status, deadline, viewed_at, answer |
| `activity_entries` | subject (polymorphic), actor, kind, payload, **internal bool** |

Derived statuses (`deriveEventStatus`, `deriveServiceRequestStatus`) are recomputed by a domain service at the end of every Action that touches the event and stored, so lists can filter and index them. The **customer status** is a separate mapping (table in `MOBILE_APP_INTEGRATION.md`), stored in its own column so the app never sees internal values.

### 6.4 Quotations, proposals, decisions

| Table | Notes |
| --- | --- |
| `quotations` | quotation_request_id, partner_id, status, current_version, approved_version |
| `quotation_versions` | append-only; content jsonb (`QuotationContent`), computed totals columns, author (partner/staff-negotiated), reason |
| `quotation_reviews` | review actions, line comments jsonb |
| `pricing_decisions` | customer_price, partner_payable, commission, margin_bp, status, maker_id, checker_id |
| `proposals` | event_id, status, current_version, published_version, internal_notes |
| `proposal_versions` | append-only; packages + lines jsonb pinned to quotation_version ids; **customer snapshot jsonb** written at publish time (output of `toCustomerView`) — the app reads only this snapshot |
| `customer_decisions` | proposal_id, version, kind, package_id, line_ids, optional_ids, channel, channel_detail, message, actor, idempotency_key |

### 6.5 Bookings and money

| Table | Notes |
| --- | --- |
| `bookings` | reference, event_id, service_request_id, partner_id, proposal_line ref, status, agreed_amount, partner_payable, commission, scope jsonb, date/time, status_before_cancellation, completed_by_partner_at, version |
| `booking_revisions`, `booking_change_requests` | change requests are the app's modification/cancellation requests; staff decisions link to booking actions |
| `payments` | booking_id, label, kind (advance/instalment/balance), amount, due_date, status, amount_received, receipt_number |
| `payment_proofs` | payment_id, attachment_id, amount, method, reference, submitted_by, decision |
| `invoices` | number (GST series), booking_id, totals, pdf attachment |
| `partner_settlements`, `settlement_adjustments` | review_cycle, cycle_maker_ids (maker-checker), payout_reference |
| `commission_rules`, `commissions` | |
| `refunds` | requested/approved/refunded amounts, responsible_party, requester_id, decider_id |

Database constraints back the important rules: amounts ≥ 0 where required, `unique(booking_id)` on reviews, `check (checker_id <> maker_id)` on pricing decisions and refunds, partial unique index "one accepted decision per proposal version".

### 6.6 Communication, operations, platform

`conversations` (channel customer/partner, event_id?, assignee, status), `messages` (kind `message`\|`internal_note`\|`call_log`\|`system`, **topic** for the app's kinds, sender_kind, client_id unique per conversation, attachments), `message_templates`, `tasks` (auto_key unique for automatic tasks), `support_tickets`, `saved_filters`, `notifications` (recipient polymorphic, type, dedupe_key unique per recipient, payload, read_at), `notification_preferences`, `outbox_events`, `notification_deliveries` (channel, provider_id, status, error), `attachments` (owner, purpose, visibility `internal\|customer\|partner\|shared`, s3_key, mime, size, sha256, scan_status), `audit_logs` (append-only; actor, action, entity, before/after jsonb, reason, ip, request_id), `idempotency_keys`, `system_settings` (single row jsonb + history).

---

## 7. Business rules engine

Ported from the console mock, which already has these rules and their tests (`rules.spec.ts`, `core/domain/*.spec.ts`).

- **State machines** — `QUOTATION`, `PROPOSAL`, `INVITATION`, `BOOKING`, `PAYMENT`, `SETTLEMENT`, `REFUND`, `TICKET`, `TASK` transition tables become PHP enums with an `allowedTransitions()` map. `StateMachine::transition($model, $to, $reason)` throws `TransitionError` → 409.
- **Money** — `QuotationCalculator`, `ProposalCalculator`, commission resolution (`resolveCommission`, `marginBp`, `settlementPaidAndRemaining`) are ported to `Shared/Money` as pure functions.
- **Maker-checker** — nobody approves their own request (pricing overrides, proposal approval, settlement approval, refund decisions), including super admin. Enforced in Actions and by DB `check` constraints.
- **Visibility** — `canSeeEvent`, finance-figure visibility, partner scoping and customer allow-lists are Policies used by every surface. Records outside scope return 404.
- **Automatic tasks** — `autoKey` tasks (revision, reconfirm-reschedule, confirm-completion, follow-ups) created by Actions; unique on `auto_key` so retries do not duplicate.
- **Scheduler** (every 5 min unless noted): mark payments overdue; invitation deadline reminders/overdue; proposal expiry (`validUntil` end of IST day); settlement eligibility after completion; task reminders; OTP/idempotency/token cleanup (daily); notification digest (daily 09:00 IST).

Open gaps already identified in `ROLE_PERMISSION_MATRIX.md` § Gaps are resolved here as: finance staff see only events linked to payments/settlements they work on (stricter rule); suspending a partner revokes all its users' sessions immediately.

---

## 8. Security and privacy

| Concern | Design |
| --- | --- |
| Authentication | Console: session cookie (`HttpOnly`, `Secure`, `SameSite=Lax`), 12-h idle timeout, TOTP MFA mandatory for staff, optional for partners. Mobile: OTP + device-bound token, revocable from Profile → Devices and by staff. |
| Authorisation | Route permission middleware + Policies + Action-level checks. Frontend guards are convenience only. |
| Data minimisation | Per-surface Resources built from allow-lists; contract tests assert forbidden keys (`partnerPayable`, `commission`, `internalNotes`, `marginBp`, partner phone, …) never appear in any `/app` or `/partner` response. |
| PII at rest | Phone, email, bank details, MFA secrets encrypted (Laravel encrypted casts, KMS-managed key); blind-index hashes for lookup. RDS + S3 encryption on. |
| Files | Private bucket; uploads scanned by ClamAV before visibility flips to available; type/size limits from `system_settings`; signed URLs 5 min; `Content-Disposition: attachment` for non-images; customer-facing files never include `internal`/`partner` visibility. |
| Logging | Structured logs with request id; a scrubber removes tokens, OTPs, phone, email, addresses. Audit log for every state change, settings change and permission change; append-only (DB role has no UPDATE/DELETE). |
| Abuse | Rate limits: OTP per phone (3/10 min, 10/day) and per IP; login 5/min; uploads 30/h per user; global 120 req/min per token. WAF on ALB. |
| Compliance | DPDP Act 2023: consent records, purpose-limited notifications, deletion request workflow (soft-delete + anonymise after 30 days, keep invoices for GST retention 8 years), data in India. TRAI DLT templates for SMS. |
| Secrets | AWS Secrets Manager; nothing in the repo or client builds. Dev-only features (`devCode`, demo accounts, simulations) do not exist in the backend at all; staging uses a fixed OTP only for allow-listed test numbers. |

---

## 9. Notifications

### 9.1 Pipeline

1. An Action records an **outbox event** in the same transaction (`proposal.published`, `payment.overdue`, …).
2. A queue worker turns it into `notifications` rows per recipient, using a dedupe key (`(recipient, dedupeKey)` unique), preferences and consent.
3. Per channel, a delivery job sends it and records `notification_deliveries` (status from provider webhooks).

Nothing is ever reported as "delivered" without a provider receipt, in line with the console's "recorded, not delivered" wording.

### 9.2 Channels

| Channel | v1 | Use |
| --- | --- | --- |
| In-app list | ✓ | Everyone |
| Push (FCM) | ✓ | Customers; data message also triggers a refresh of the affected screen |
| SMS (MSG91) | ✓ OTP + critical only | OTP, booking confirmed, payment overdue |
| Email (SES) | ✓ staff/partner | Invitations, resets, receipts/invoices |
| WhatsApp (Cloud API via MSG91/Gupshup) | v2 | Needs opt-in consent and approved templates |

### 9.3 Customer triggers

`careAssigned`, `clarificationRequested`, `quotationPublished`, `quotationRevised`, `quotationExpiring`, `bookingConfirmed`, `bookingChanged`, `paymentReminder`, `paymentVerified`, `paymentRejected`, `message`, `serviceCompleted`, `reviewRequest`, `supportUpdate`, `collaboratorJoined` — mapped from console Actions as listed in `MOBILE_APP_INTEGRATION.md` § Notifications. Staff/partner types stay as the console's 19 types.

### 9.4 Freshness

- Console: polls notifications every 60 s (already built); lists refresh on focus.
- Mobile: pull-to-refresh + FCM data messages (`{ type, entity, id }`) that invalidate the matching Riverpod provider.
- v2: Laravel Reverb WebSockets for live chat in both apps.

---

## 10. Payments roadmap

| Phase | Customer side | Staff side |
| --- | --- | --- |
| **v1 (launch)** | Pays by UPI/bank transfer/cash outside the app; uploads proof with amount, method, reference | Verifies or rejects proof; records direct payments; generates GST invoice; records settlements and refunds made by bank transfer (reference only) |
| **v2** | Razorpay Checkout / payment links in-app; webhook marks payment `verified` automatically (signature-checked, idempotent on `payment_id`) | Reconciliation report; manual proofs still accepted |
| **v3 (optional)** | — | RazorpayX payouts for settlements, only after maker-checker approval, with a daily limit |

No phase lets the console move money without a second approver.

---

## 11. Infrastructure and operations

| Item | Plan |
| --- | --- |
| Environments | `local` (Docker Compose: php-fpm, nginx, postgres, redis, minio, mailpit), `staging`, `production` |
| Runtime | 2× web tasks (autoscale 2–6), 1–3 queue workers (Horizon), 1 scheduler; PHP OPcache, Octane optional later |
| Data | RDS Postgres Multi-AZ, PITR 7 days + daily snapshots 30 days; S3 versioning; restore drill quarterly |
| CI/CD | GitHub Actions: lint (Pint, PHPStan level 8), tests, OpenAPI diff check, build image, deploy staging on `main`, production on tag; migrations run as a pre-deploy task |
| Monitoring | Sentry, CloudWatch alarms (5xx rate, queue depth, failed jobs, OTP send failures), uptime check on `/health` |
| Targets | p95 < 300 ms for reads, < 600 ms for writes; 99.5 % monthly availability in v1 |
| Seed data | A seeder ports the console's mock seed (30 customers, 25 partners, 40 events…) for staging, so both apps can be demoed against a real backend |

---

## 12. Testing strategy

1. **Golden money fixtures** — JSON files of inputs and expected outputs for quotation, proposal and commission calculations, run by the PHP tests, the console's Vitest specs and the Flutter tests. One calculation, three implementations, one truth.
2. **Rule tests** — port `rules.spec.ts` and the domain specs to Pest; one test per state transition and maker-checker rule.
3. **Contract tests** — the OpenAPI spec is validated against real responses in feature tests; a "forbidden fields" test walks every `/app` and `/partner` response.
4. **Client checks** — the console's HTTP repositories and the Flutter `api_repositories.dart` are run against staging with a smoke suite (sign-in, create event, publish proposal, accept, upload proof, verify).
5. **Security** — authorisation matrix tests generated from `ROLE_PERMISSION_MATRIX.md`; OWASP ZAP baseline on staging before launch.

---

## 13. Delivery plan

| Milestone | Scope | Outcome |
| --- | --- | --- |
| **M0 — Foundations** (1–2 wk) | Repo, Docker, CI, OpenAPI skeleton, Identity (staff login + MFA, customer OTP + tokens), roles/permissions, audit, uploads | Both apps can sign in against staging |
| **M1 — Catalogue & events** (2 wk) | Catalog, content, customers, partners, events + service requests (app create/submit, console verify/assign) | A customer enquiry from the phone appears in the console |
| **M2 — Sourcing & offers** (3 wk) | Invitations, partner workspace quotations, review, pricing, proposals, publish, customer decision | End-to-end: enquiry → quotations → proposal → customer accepts in app |
| **M3 — Bookings & money** (3 wk) | Bookings, partner confirmation, payments + proofs, invoices, settlements, commissions, refunds, change requests | Full lifecycle to settlement |
| **M4 — Comms & notifications** (2 wk) | Conversations, support, tasks, notifications pipeline, FCM, SMS, email | Customers get push/SMS; staff get in-app |
| **M5 — Insights & hardening** (2 wk) | Dashboard, reports, search, calendar, load test, security review, DPDP flows, backups drill | Launch readiness |

Roughly 13–15 weeks for one senior Laravel developer plus part-time help on both clients; parallel work can shorten M2–M4.

---

## 14. Changes needed in the two apps

| # | App | Change | Reason |
| --- | --- | --- | --- |
| 1 | Console | Prefix staff calls with `/admin`, public calls with `/public` (partner calls already use `/partner`) | Path collisions with the customer API |
| 2 | Console | Read `meta.currentPage/perPage` (keep `current_page` fallback) | One casing everywhere |
| 3 | Console | Send `version` (integer) in `If-Unmodified-Since-Version` instead of `updatedAt` | Clock-independent concurrency |
| 4 | Mobile | Rename snake_case request keys (`line_ids`, `optional_extra_ids`, `attachment_id`, `client_id`, `related_quotation_id`) to camelCase | One casing |
| 5 | Mobile | Map snake_case status codes to Dart enums in one mapper | Stable codes from the server |
| 6 | Mobile | Retire per-quotation accept/decline; accept proposals with `packageId` + `lineIds` + `optionalIds` | Customers only see proposals (decided business rule) |
| 7 | Mobile | Payment proof sends `amount` and `method` (+ `reference` unless cash) | Staff verification needs them |
| 8 | Mobile | Show server-computed tax-inclusive amounts; keep calculators for drafts/previews only | Server owns money |
| 9 | Mobile | Register FCM token via `POST /app/devices` after sign-in | Push |
| 10 | Both | Generate API clients/types from the OpenAPI file (or check against it in CI) | Prevent drift |

---

## 15. Business decisions (approved 14 Dec 2026)

| # | Question | Decision |
| --- | --- | --- |
| 1 | Hosting: AWS managed services or a single VPS (Forge/DigitalOcean) to start? | AWS `ap-south-1` |
| 2 | SMS provider and sender ID; DLT registration owner | MSG91 |
| 3 | Do customers ever see the partner's phone after confirmation? | No — contact through CatApp coordinator |
| 4 | Online payments at launch (v2 earlier)? | v1 manual proofs only |
| 5 | Booking `disputed` and refund states shown to customers | Show `inProgress` ("We're looking into it") |
| 6 | Proposal `withdrawn`: hide or show to customer | Hide, with a system message in the conversation |
| 7 | WhatsApp notifications in v1? | v2, opt-in |
| 8 | Data retention for cancelled enquiries and chats | 3 years, then anonymise |
| 9 | Staff MFA: TOTP only, or also SMS fallback? | TOTP only, admin reset |
