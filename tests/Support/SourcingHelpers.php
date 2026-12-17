<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Customers\Actions\EnsureCustomerForAccount;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Actions\Support\ChangedBy;
use App\Modules\Events\Actions\Support\ServiceRequests;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\RequirementRevision;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Proposals\Domain\DecisionChannel;
use App\Modules\Proposals\Domain\DecisionKind;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Domain\QuotationVersionKind;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationReview;
use App\Modules\Quotations\Models\QuotationVersion;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Shared\Money\Money;
use App\Shared\Money\ProposalCalculator;
use App\Shared\Money\QuotationCalculator;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Support\Carbon;

/*
 * M2 test factories (WP0, spec § 11.2 item 8), shared by the Sourcing,
 * Quotations and Proposals packages. Function prefixes: `sourcing*`,
 * `quotations*`, `proposals*`.
 *
 * Every helper writes rows through the MODELS only (no HTTP, no M2 Actions),
 * so it works before the packages' Actions exist and leaves no auth state
 * behind. Side effects the Actions would add (audit, activity, tasks, outbox)
 * are NOT written; assert those only on rows your own Action created.
 * Each helper recomputes the event's derived statuses at the end, so
 * `status_internal` / `status_customer` are what the real flow would give.
 *
 * Typical chain:
 *   $event = sourcingVerifiedEvent(['catering', 'photography']);
 *   $sr = sourcingServiceRequest($event, 'catering');
 *   $partner = sourcingPartner('catering');               // + active partner user
 *   $inv = sourcingInvitation($sr, $partner);             // status sent
 *   $q = quotationsSubmitted($inv);                       // v1, invitation quoted
 *   $q = quotationsApproved($q);                          // approved v1 + active pricing (12 %)
 *   $p = proposalsPublished($event, [$q]);                // published v1 + customer snapshot
 *   proposalsAccepted($p, ['line-1'], ['line-1:o1']);     // decision + accepted_lines
 * or all at once: `sourcingScenario()`.
 *
 * Golden figures of the defaults (`quotationsContent()`):
 *   one item 200 plate × ₹450, tax 5 % → version total 9,450,000 paise;
 *   optional extra `o1` ₹1,000 + 18 % = 118,000 with tax;
 *   approved with 12 %: commission 1,134,000, customer price 10,584,000.
 */

// ------------------------------------------------------------------ people & events

/** Seeds the catalogue (event types, services, forms) once per test; idempotent. */
function sourcingSeedCatalog(): void
{
    if (! ServiceCategory::query()->exists()) {
        catalogSeed();
    }
}

/** A customer-care staff user, used as the assigned executive. */
function sourcingExecutive(string $name = 'Asha Executive'): User
{
    $user = staffUser(['customer_care']);
    $user->forceFill(['name' => $name])->save();

    return $user->refresh();
}

/**
 * A submitted, assigned and verified event with one service request per
 * service (status `underReview` until invitations exist). Defaults: wedding,
 * 30 days ahead (IST), 250 guests, Kochi.
 *
 * @param  list<string>  $services  service category ids (catalogue ids, e.g. catering, photography, decoration, venue)
 * @param  array{customer?: Customer, executive?: User, date?: string, location?: string, guests?: int, name?: string}  $options
 */
function sourcingVerifiedEvent(array $services = ['catering'], array $options = []): Event
{
    sourcingSeedCatalog();
    $executive = $options['executive'] ?? sourcingExecutive();
    $customer = $options['customer'] ?? customersMake();
    $now = Carbon::now();

    $event = new Event;
    $event->reference = ReferenceNumbers::next('EVT');
    $event->customer_id = $customer->id;
    $event->name = $options['name'] ?? 'Asha & Rahul wedding';
    $event->category_id = 'wedding';
    $event->date = Carbon::parse($options['date'] ?? eventsDate(30));
    $event->guest_count = $options['guests'] ?? 250;
    $event->location = $options['location'] ?? 'Kochi';
    $event->lead_source = LeadSource::Phone;
    $event->created_by_staff_id = $executive->id;
    $event->assigned_executive_id = $executive->id;
    $event->is_draft = false;
    $event->submitted_at = $now;
    $event->requirements_verified_at = $now;
    $event->last_activity_at = $now;
    $event->save();

    foreach (array_values($services) as $i => $serviceId) {
        $service = ServiceCategory::query()->findOrFail($serviceId);
        $answers = $serviceId === 'catering' ? eventsCateringAnswers() : [];
        ServiceRequests::create($event, $service, $answers, '', ChangedBy::staff($executive), $i);
    }

    return sourcingRefresh($event);
}

/**
 * An app customer signed in through the real OTP flow, with the CRM customer
 * the app creates. Pass `customer` to `sourcingVerifiedEvent()` and the token
 * to `eventsApp()`.
 *
 * @return array{token: string, customer: Customer, accountId: string}
 */
function sourcingAppCustomer(string $phone = '9876543210'): array
{
    $signIn = customerSignIn($phone);
    $account = CustomerAccount::query()->findOrFail($signIn['customer']['id']);
    $customer = app(EnsureCustomerForAccount::class)($account, 'Asha Menon', 'Kochi');

    return ['token' => $signIn['token'], 'customer' => $customer, 'accountId' => $account->id];
}

/** The event's live service request for a service category. */
function sourcingServiceRequest(Event $event, string $service = 'catering'): ServiceRequest
{
    return ServiceRequest::query()
        ->where('event_id', $event->id)
        ->where('service_category_id', $service)
        ->whereNull('cancelled_at')
        ->sole();
}

/** Recomputes the derived statuses and returns a fresh event with ordered service requests. */
function sourcingRefresh(Event $event): Event
{
    app(EventStatusRefresher::class)->refresh($event);

    return Event::query()
        ->with(['serviceRequests' => fn ($q) => $q->orderBy('sort_order')->orderBy('created_at')])
        ->findOrFail($event->id);
}

// ------------------------------------------------------------------ partners & invitations

/**
 * A verified, active partner offering `$service` in `$city`, with one active
 * partner user (`sourcingPartnerUser()`; password `correct-horse-battery`,
 * sign in with `partnersSignIn()`).
 *
 * @param  array<string, mixed>  $attributes  service_partners columns
 */
function sourcingPartner(string $service = 'catering', string $city = 'Kochi', array $attributes = []): ServicePartner
{
    sourcingSeedCatalog();
    $partner = partnersMake(['city' => $city, ...$attributes], [$service]);
    partnersUserFor($partner);

    return $partner;
}

/** The (first) partner user of a partner. */
function sourcingPartnerUser(ServicePartner $partner): User
{
    return User::query()->where('partner_id', $partner->id)->orderBy('created_at')->firstOrFail();
}

/**
 * A quotation request as `SendQuotationRequests` would create it: status
 * `sent`, deadline 48 h ahead, sent by the event's executive, matched by
 * eligibility. Override any column (e.g. `status`, `deadline`, `sent_at`).
 *
 * @param  array<string, mixed>  $attributes  quotation_requests columns
 */
function sourcingInvitation(ServiceRequest $sr, ServicePartner $partner, array $attributes = []): QuotationRequest
{
    $event = Event::query()->findOrFail($sr->event_id);
    $now = Carbon::now();

    $inv = new QuotationRequest;
    $inv->forceFill([
        'service_request_id' => $sr->id,
        'event_id' => $sr->event_id,
        'partner_id' => $partner->id,
        'status' => InvitationStatus::Sent,
        'sent_at' => $now,
        'sent_by_id' => $event->assigned_executive_id,
        'deadline' => $now->copy()->addHours(48),
        'requirement_version_seen' => max(1, (int) RequirementRevision::query()->where('service_request_id', $sr->id)->max('version')),
        'matched_by' => QuotationRequest::MATCHED_AUTO,
        'manual_reasons' => [],
        ...$attributes,
    ])->save();

    sourcingRefresh($event);

    return $inv->refresh();
}

// ------------------------------------------------------------------ quotations

/**
 * A valid `QuotationContent` (passes `QuotationCalculator::validate`):
 * 200 plate × ₹450 at 5 % tax (total 9,450,000), optional extra `o1`
 * (₹1,000 + 18 %), 30 % advance, valid 30 days (IST). Override any key.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function quotationsContent(array $overrides = []): array
{
    return [
        'packageName' => 'Classic sadya',
        'description' => 'Traditional Kerala vegetarian feast.',
        'items' => [
            ['id' => 'i1', 'name' => 'Veg buffet', 'description' => '', 'method' => 'per_plate', 'quantity' => 200, 'unit' => 'plate', 'unitPrice' => 45_000, 'discountBp' => 0, 'taxBp' => 500],
        ],
        'charges' => [],
        'complimentary' => [],
        'optional' => [
            ['id' => 'o1', 'title' => 'Dessert bar', 'description' => '', 'price' => 100_000, 'taxBp' => 1800],
        ],
        'inclusions' => ['Service staff'],
        'exclusions' => [],
        'terms' => '',
        'cancellationTerms' => '',
        'advance' => ['basisPoints' => 3000, 'dueDays' => 3],
        'validUntil' => Carbon::now(BusinessDate::TIMEZONE)->addDays(30)->toDateString(),
        'availabilityConfirmed' => true,
        ...$overrides,
    ];
}

/**
 * Appends an immutable version row (figures from `QuotationCalculator`) and
 * bumps `current_version`. Used by `quotationsSubmitted()`; call it again for
 * a revision (`kind` partner_revision) or a negotiated version.
 *
 * @param  array<string, mixed>  $content
 */
function quotationsAddVersion(Quotation $q, array $content, QuotationVersionKind $kind = QuotationVersionKind::PartnerSubmission, ?User $author = null, ?string $reason = null): QuotationVersion
{
    $author ??= User::query()->where('partner_id', $q->partner_id)->orderBy('created_at')->first() ?? partnersUserFor(ServicePartner::query()->findOrFail($q->partner_id));
    $b = QuotationCalculator::calculate($content);
    $number = $q->current_version + 1;

    $v = new QuotationVersion;
    $v->forceFill([
        'quotation_id' => $q->id,
        'version' => $number,
        'kind' => $kind,
        'content' => $content,
        'total' => $b['baseTotal'],
        'items_base' => $b['itemsBase'],
        'discount_total' => $b['discountTotal'],
        'tax_total' => $b['taxTotal'],
        'advance' => $b['advance'],
        'reason' => $reason,
        'author_type' => $author->partner_id !== null ? 'partner' : 'staff',
        'author_id' => $author->id,
        'author_name' => $author->name,
        'partner_agreed' => $kind === QuotationVersionKind::Negotiated ? true : null,
    ])->save();

    $q->forceFill(['current_version' => $number, 'submitted_at' => Carbon::now()])->save();

    return $v;
}

/**
 * A submitted quotation for an invitation, as the partner's submit would
 * leave it: reference `QUO-…`, status `submitted`, version 1 (no working
 * draft), review log `submitted`, invitation `quoted` (+ `responded_at`).
 * Pass `alternative_of` in `$attributes` for an alternative.
 *
 * @param  array<string, mixed>|null  $content  defaults to `quotationsContent()`
 * @param  array<string, mixed>  $attributes  quotations columns (e.g. `status`)
 */
function quotationsSubmitted(QuotationRequest $invitation, ?array $content = null, array $attributes = []): Quotation
{
    $content ??= quotationsContent();
    $sr = ServiceRequest::query()->findOrFail($invitation->service_request_id);

    $q = new Quotation;
    $q->forceFill([
        'reference' => ReferenceNumbers::next('QUO'),
        'event_id' => $invitation->event_id,
        'service_request_id' => $invitation->service_request_id,
        'quotation_request_id' => $invitation->id,
        'partner_id' => $invitation->partner_id,
        'service_category_id' => $sr->service_category_id,
        'status' => QuotationStatus::Submitted,
        'draft' => null,
        'current_version' => 0,
        ...$attributes,
    ])->save();

    $v = quotationsAddVersion($q, $content);
    $author = User::query()->findOrFail($v->author_id);
    quotationsLog($q, 'submitted', $author, version: 1);

    $invitation->forceFill([
        'status' => InvitationStatus::Quoted,
        'responded_at' => $invitation->responded_at ?? Carbon::now(),
    ])->save();

    sourcingRefresh(Event::query()->findOrFail($invitation->event_id));

    return $q->refresh();
}

/**
 * Approves the latest version and records an active pricing decision, as
 * the staff approve flow would: partner payable = version total,
 * commission = `$commissionBp` of it (source `default`, 12 % like the seed),
 * customer price = payable + commission (or `$customerPrice` → source
 * `manual`, override when it differs). Accepts an invitation (submits the
 * default content first) or a quotation.
 */
function quotationsApproved(QuotationRequest|Quotation $subject, int $commissionBp = 1200, ?int $customerPrice = null, ?User $maker = null): Quotation
{
    $q = $subject instanceof QuotationRequest ? quotationsSubmitted($subject) : $subject;
    $event = Event::query()->findOrFail($q->event_id);
    $maker ??= User::query()->findOrFail($event->assigned_executive_id);
    $version = $q->latestVersion() ?? throw new LogicException('quotationsApproved() needs a submitted version.');

    $payable = $version->total;
    $commission = Money::percentOf($payable, $commissionBp);
    $price = $customerPrice ?? $payable + $commission;

    PricingDecision::query()->where('quotation_id', $q->id)->where('status', PricingStatus::Active->value)->update(['status' => PricingStatus::Replaced->value]);
    $p = new PricingDecision;
    $p->forceFill([
        'quotation_id' => $q->id,
        'quotation_version' => $version->version,
        'partner_payable' => $payable,
        'commission' => $price - $payable,
        'customer_price' => $price,
        'platform_revenue' => $price - $payable,
        'commission_source' => $customerPrice === null ? 'default' : 'manual',
        'override' => $customerPrice !== null && $customerPrice !== $payable + $commission,
        'override_reason' => $customerPrice !== null && $customerPrice !== $payable + $commission ? 'Test price' : null,
        'status' => PricingStatus::Active,
        'maker_id' => $maker->id,
        'maker_name' => $maker->name,
    ])->save();

    $q->forceFill(['status' => QuotationStatus::Approved, 'approved_version' => $version->version])->save();
    quotationsLog($q, 'approved', $maker, version: $version->version);

    sourcingRefresh($event);

    return $q->refresh();
}

/** Appends a review-log entry (`quotation_reviews`). */
function quotationsLog(Quotation $q, string $action, ?User $by = null, ?string $note = null, ?int $version = null): QuotationReview
{
    $r = new QuotationReview;
    $r->forceFill([
        'quotation_id' => $q->id,
        'action' => $action,
        'note' => $note,
        'version' => $version,
        'by_type' => $by === null ? 'system' : ($by->partner_id !== null ? 'partner' : 'staff'),
        'by_id' => $by?->id,
        'by_name' => $by !== null ? $by->name : 'CatApp system',
    ])->save();

    return $r;
}

// ------------------------------------------------------------------ proposals

/**
 * A `ProposalLine` for a quotation's approved version, priced from its
 * active pricing decision (falls back to the version total when there is
 * none): customerAmount = customer price, partnerPayable = partner payable,
 * taxIncluded = the version's tax. Title "{service} — {partner}".
 *
 * @return array<string, mixed>
 */
function proposalsLine(Quotation $q, string $lineId = 'line-1'): array
{
    $version = $q->versionRow($q->approved_version ?? $q->current_version) ?? throw new LogicException('proposalsLine() needs a quotation version.');
    $pricing = PricingDecision::query()->where('quotation_id', $q->id)->where('status', PricingStatus::Active->value)->first();
    $service = ServiceCategory::query()->findOrFail($q->service_category_id);
    $partner = ServicePartner::query()->findOrFail($q->partner_id);

    return [
        'id' => $lineId,
        'serviceRequestId' => $q->service_request_id,
        'serviceCategoryId' => $q->service_category_id,
        'quotationId' => $q->id,
        'quotationVersion' => $version->version,
        'partnerId' => $q->partner_id,
        'title' => "{$service->name} — {$partner->business_name}",
        'description' => $version->content['packageName'] ?? null,
        'inclusions' => array_values((array) ($version->content['inclusions'] ?? [])),
        'customerAmount' => $pricing !== null ? $pricing->customer_price : $version->total,
        'partnerPayable' => $pricing !== null ? $pricing->partner_payable : $version->total,
        'taxIncluded' => $version->tax_total,
    ];
}

/**
 * An internal `ProposalVersion` with one package holding one line per
 * quotation (`line-1`, `line-2`, …) and each quotation's optional extras as
 * `"{lineId}:{extraId}"`. 30 % advance, no proposal taxes, partial
 * acceptance allowed, valid 14 days. Override version keys via `$version`
 * and package keys via `$package`.
 *
 * @param  list<Quotation>  $quotations
 * @param  array<string, mixed>  $version
 * @param  array<string, mixed>  $package
 * @return array<string, mixed>
 */
function proposalsVersion(array $quotations, array $version = [], array $package = [], ?User $author = null): array
{
    $lines = [];
    $optional = [];
    foreach (array_values($quotations) as $i => $q) {
        $line = proposalsLine($q, 'line-'.($i + 1));
        $lines[] = $line;
        $content = $q->versionRow($line['quotationVersion'])?->content ?? [];
        foreach ((array) ($content['optional'] ?? []) as $o) {
            $optional[] = ['id' => $line['id'].':'.$o['id'], 'title' => $o['title'], 'description' => $o['description'] ?? null, 'price' => $o['price'], 'taxBp' => $o['taxBp'] ?? 0];
        }
    }

    return [
        'version' => 1,
        'title' => 'Your wedding services',
        'introduction' => 'Here is what we recommend.',
        'packages' => [[
            'id' => 'pkg-1',
            'tier' => 'premium',
            'name' => 'Recommended',
            'summary' => null,
            'lines' => $lines,
            'discount' => null,
            'complimentary' => [],
            'optional' => $optional,
            'recommended' => true,
            ...$package,
        ]],
        'allowPartialAcceptance' => true,
        'terms' => 'Standard CatApp terms.',
        'cancellationTerms' => 'Advance is refundable up to 30 days before the event.',
        'paymentTerms' => (string) config('catapp.sourcing.proposal.payment_terms'),
        'advance' => ['basisPoints' => 3000, 'dueDays' => 3],
        'validUntil' => Carbon::now(BusinessDate::TIMEZONE)->addDays(14)->toDateString(),
        'taxes' => [],
        'createdById' => $author?->id,
        'createdByName' => $author !== null ? $author->name : 'CatApp',
        'createdAt' => Carbon::now()->toIso8601ZuluString(),
        ...$version,
    ];
}

/**
 * The § 6 customer snapshot of an internal version: allow-listed fields only
 * (no partnerPayable, taxIncluded, quotation/partner ids, internal data).
 * Mirrors what WP-C's `CustomerSnapshot::build` must produce; once that
 * exists prefer it in new tests.
 *
 * @param  array<string, mixed>  $version
 * @return array<string, mixed>
 */
function proposalsSnapshot(array $version, Proposal $proposal): array
{
    $serviceIds = [];
    $partnerIds = [];
    foreach ($version['packages'] as $pkg) {
        foreach ($pkg['lines'] as $l) {
            $serviceIds[] = $l['serviceCategoryId'];
            $partnerIds[] = $l['partnerId'];
        }
    }
    $services = ServiceCategory::query()->whereIn('id', $serviceIds)->get()->mapWithKeys(fn (ServiceCategory $c) => [$c->id => $c->name])->all();
    $partners = ServicePartner::query()->whereIn('id', $partnerIds)->pluck('business_name', 'id')->all();

    return [
        'id' => $proposal->id,
        'reference' => $proposal->reference,
        'eventId' => $proposal->event_id,
        'version' => $version['version'],
        'title' => $version['title'],
        'introduction' => $version['introduction'],
        'publishedAt' => $version['publishedAt'] ?? null,
        'validUntil' => $version['validUntil'],
        'allowPartialAcceptance' => $version['allowPartialAcceptance'],
        'terms' => $version['terms'],
        'cancellationTerms' => $version['cancellationTerms'],
        'paymentTerms' => $version['paymentTerms'],
        'advance' => [
            'basisPoints' => $version['advance']['basisPoints'] ?? null,
            'fixedAmount' => $version['advance']['fixedAmount'] ?? null,
            'dueDays' => $version['advance']['dueDays'] ?? 0,
        ],
        'taxes' => array_map(fn (array $t) => ['label' => $t['label'], 'basisPoints' => $t['basisPoints']], $version['taxes']),
        'changeSummary' => $version['changeSummary'] ?? null,
        'packages' => array_map(function (array $pkg) use ($version, $services, $partners): array {
            $b = ProposalCalculator::calculatePackage($pkg, $version);

            return [
                'id' => $pkg['id'],
                'tier' => $pkg['tier'],
                'name' => $pkg['name'],
                'summary' => $pkg['summary'] ?? null,
                'recommended' => (bool) ($pkg['recommended'] ?? false),
                'discount' => isset($pkg['discount']) ? ['label' => $pkg['discount']['label'], 'type' => $pkg['discount']['type'], 'value' => $pkg['discount']['value']] : null,
                'lines' => array_map(fn (array $l) => [
                    'id' => $l['id'],
                    'serviceRequestId' => $l['serviceRequestId'],
                    'serviceCategoryId' => $l['serviceCategoryId'],
                    'serviceName' => $services[$l['serviceCategoryId']] ?? $l['serviceCategoryId'],
                    'title' => $l['title'],
                    'description' => $l['description'] ?? null,
                    'inclusions' => $l['inclusions'] ?? [],
                    'partnerName' => $partners[$l['partnerId']] ?? '',
                    'amount' => $l['customerAmount'],
                ], $pkg['lines']),
                'complimentary' => array_map(fn (array $c) => ['title' => $c['title'], 'description' => $c['description'] ?? null, 'indicativeValue' => $c['indicativeValue'] ?? null], $pkg['complimentary'] ?? []),
                'optional' => array_map(fn (array $o) => [
                    'id' => $o['id'],
                    'lineId' => explode(':', $o['id'], 2)[0],
                    'title' => $o['title'],
                    'description' => $o['description'] ?? null,
                    'price' => $o['price'],
                    'taxBp' => $o['taxBp'] ?? 0,
                    'priceWithTax' => $o['price'] + Money::percentOf($o['price'], $o['taxBp'] ?? 0),
                ], $pkg['optional'] ?? []),
                'totals' => [
                    'subtotal' => $b['subtotal'],
                    'discount' => $b['discount'],
                    'extraTax' => $b['extraTax'],
                    'total' => $b['total'],
                    'advance' => $b['advance'],
                    'balance' => $b['balance'],
                    'complimentaryValue' => $b['complimentaryValue'],
                ],
            ];
        }, $version['packages']),
    ];
}

/**
 * A proposal published to the customer (auto-approved below threshold),
 * built from approved quotations: reference `PRP-…`, status `published`
 * (override with `status`, e.g. `viewed`), draft = published version 1,
 * one `proposal_versions` row with content + customer snapshot. Pass
 * `version` / `package` overrides for `proposalsVersion()`.
 *
 * @param  list<Quotation>  $quotations  approved (see `quotationsApproved()`)
 * @param  array{version?: array<string, mixed>, package?: array<string, mixed>, status?: ProposalStatus, publisher?: User}  $options
 */
function proposalsPublished(Event $event, array $quotations, array $options = []): Proposal
{
    $publisher = $options['publisher'] ?? User::query()->findOrFail($event->assigned_executive_id);
    $now = Carbon::now();
    $version = proposalsVersion($quotations, $options['version'] ?? [], $options['package'] ?? [], $publisher);
    $version['publishedAt'] = $now->toIso8601ZuluString();
    $version['publishedById'] = $publisher->id;

    $proposal = new Proposal;
    $proposal->forceFill([
        'reference' => ReferenceNumbers::next('PRP'),
        'event_id' => $event->id,
        'status' => $options['status'] ?? ProposalStatus::Published,
        'draft' => $version,
        'draft_version' => $version['version'],
        'published_version' => $version['version'],
        'approval_requested_at' => $now,
        'approval_requested_by_id' => $publisher->id,
        'approval_decided_at' => $now,
        'approval_decision' => 'auto_approved',
        'approval_note' => 'Below approval threshold — approved automatically.',
    ])->save();

    $srIds = [];
    foreach ($version['packages'] as $pkg) {
        foreach ($pkg['lines'] as $l) {
            $srIds[$l['serviceRequestId']] = true;
        }
    }

    $row = new ProposalVersion;
    $row->forceFill([
        'proposal_id' => $proposal->id,
        'version' => $version['version'],
        'content' => $version,
        'customer_snapshot' => proposalsSnapshot($version, $proposal),
        'service_request_ids' => array_keys($srIds),
        'valid_until' => $version['validUntil'],
        'published_at' => $now,
        'published_by_id' => $publisher->id,
    ])->save();

    sourcingRefresh($event);

    return $proposal->refresh();
}

/**
 * A customer acceptance written directly (decision + `accepted_lines`
 * figures from `ProposalCalculator::acceptedLines`), as `RecordCustomerDecision`
 * would leave the data: proposal `accepted` (all lines) or
 * `partially_accepted`. No supersede, tasks, outbox or activity.
 *
 * @param  list<string>|null  $lineIds  null = every line of the package
 * @param  list<string>  $optionalIds  e.g. `['line-1:o1']`
 */
function proposalsAccepted(Proposal $proposal, ?array $lineIds = null, array $optionalIds = [], string $packageId = 'pkg-1'): CustomerDecision
{
    $row = $proposal->publishedVersion() ?? throw new LogicException('proposalsAccepted() needs a published proposal.');
    $version = $row->content;
    $pkg = collect($version['packages'])->firstWhere('id', $packageId) ?? throw new LogicException("No package {$packageId}.");
    $event = Event::query()->with('customer')->findOrFail($proposal->event_id);
    $breakdown = ProposalCalculator::calculatePackage($pkg, $version, $lineIds, $optionalIds);
    $full = $breakdown['isFullAcceptance'];
    $lines = collect($pkg['lines'])->keyBy('id');

    $decision = new CustomerDecision;
    $decision->forceFill([
        'proposal_id' => $proposal->id,
        'proposal_version' => $row->version,
        'event_id' => $proposal->event_id,
        'package_id' => $packageId,
        'kind' => $full ? DecisionKind::Accepted : DecisionKind::PartiallyAccepted,
        'accepted_line_ids' => array_column($breakdown['lines'], 'lineId'),
        'selected_optional_ids' => array_values($optionalIds),
        'channel' => DecisionChannel::MobileApp,
        'channel_detail' => 'customer_app',
        'actor_type' => 'customer',
        'actor_id' => $event->customer->account_id ?? $event->customer_id,
        'actor_name' => $event->customer->name,
        'total' => $breakdown['total'],
    ])->save();

    foreach (ProposalCalculator::acceptedLines($pkg, $version, $lineIds, $optionalIds) as $f) {
        $l = $lines[$f['lineId']];
        $a = new AcceptedLine;
        $a->forceFill([
            'decision_id' => $decision->id,
            'proposal_id' => $proposal->id,
            'proposal_version' => $row->version,
            'package_id' => $packageId,
            'line_id' => $f['lineId'],
            'event_id' => $proposal->event_id,
            'service_request_id' => $l['serviceRequestId'],
            'service_category_id' => $l['serviceCategoryId'],
            'partner_id' => $l['partnerId'],
            'quotation_id' => $l['quotationId'],
            'quotation_version' => $l['quotationVersion'],
            'title' => $l['title'],
            'line_payable' => $f['linePayable'],
            'optional_ids' => $f['optionalIds'],
            'extras_amount' => $f['extrasAmount'],
            'agreed_amount' => $f['agreedAmount'],
            'partner_payable' => $f['partnerPayable'],
            'commission' => $f['commission'],
            'advance_amount' => $f['advanceAmount'],
        ])->save();
    }

    $proposal->forceFill(['status' => $full ? ProposalStatus::Accepted : ProposalStatus::PartiallyAccepted])->save();
    sourcingRefresh($event);

    return $decision;
}

// ------------------------------------------------------------------ whole flow

/**
 * The whole chain up to a published proposal: one verified event with the
 * given services, one partner (+ user) per service, invitations, submitted
 * and approved quotations (12 %), and (unless `$publish` is false) a
 * published proposal with one line per service.
 *
 * @param  list<string>  $services
 * @param  array{customer?: Customer, executive?: User}  $options  passed to `sourcingVerifiedEvent()`
 * @return array{event: Event, executive: User, partners: array<string, ServicePartner>, invitations: array<string, QuotationRequest>, quotations: array<string, Quotation>, proposal: Proposal|null}
 */
function sourcingScenario(array $services = ['catering'], bool $publish = true, array $options = []): array
{
    $event = sourcingVerifiedEvent($services, $options);
    $partners = [];
    $invitations = [];
    $quotations = [];
    foreach ($services as $service) {
        $partners[$service] = sourcingPartner($service);
        $invitations[$service] = sourcingInvitation(sourcingServiceRequest($event, $service), $partners[$service]);
        $quotations[$service] = quotationsApproved($invitations[$service]);
    }
    $proposal = $publish ? proposalsPublished($event, array_values($quotations)) : null;

    return [
        'event' => sourcingRefresh($event),
        'executive' => User::query()->findOrFail($event->assigned_executive_id),
        'partners' => $partners,
        'invitations' => array_map(fn (QuotationRequest $i) => $i->refresh(), $invitations),
        'quotations' => $quotations,
        'proposal' => $proposal,
    ];
}
