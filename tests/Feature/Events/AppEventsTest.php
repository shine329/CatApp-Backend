<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\RequirementRevision;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Files\Models\Attachment;
use Illuminate\Http\UploadedFile;

beforeEach(fn () => eventsSeed());

/** Uploads an image from the app and returns its id. */
function eventsAppUpload(string $token, string $purpose = 'eventReference'): string
{
    forgetGuards();

    return test()->withToken($token)
        ->post('/api/v1/app/uploads', ['file' => UploadedFile::fake()->image('hall.jpg', 32, 32), 'purpose' => $purpose], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');
}

it('creates a draft, ensuring the CRM customer, and lists it for its owner only', function () {
    $s = customerSignIn('9876500011');

    eventsApp($s['token'], 'POST', '/events', ['categoryId' => 'nope'])->assertStatus(422)->assertJsonPath('message', 'Choose an event type.');
    $draft = eventsApp($s['token'], 'POST', '/events', [])->assertCreated()
        ->assertJsonPath('data.categoryId', '')
        ->assertJsonPath('data.ownerId', $s['customer']['id'])
        ->assertJsonPath('data.budget.mode', 'undecided')
        ->assertJsonPath('data.venueKind', 'undecided')
        ->json('data');

    $customer = Customer::query()->where('account_id', $s['customer']['id'])->sole();
    expect($customer->lead_source->value)->toBe('mobile_app')
        ->and(AuditLog::query()->where('action', 'event.created')->sole()->after)->toEqual(['onBehalf' => false, 'leadSource' => 'mobile_app', 'draft' => true]);

    $list = eventsApp($s['token'], 'GET', '/events')->assertOk()->json('data');
    expect($list)->toHaveCount(1)
        ->and($list[0]['pendingActions'])->toBe(['Finish and submit your request'])
        ->and($list[0]['serviceRequests'])->toBe([]);

    $other = customerSignIn('9876500012');
    eventsApp($other['token'], 'GET', "/events/{$draft['id']}")->assertNotFound()->assertJsonPath('message', 'Event not found.');
    eventsApp($other['token'], 'GET', '/events')->assertOk()->assertJsonCount(0, 'data');
});

it('saves drafts with the version header and syncs services', function () {
    $s = customerSignIn('9876500021');
    $draft = eventsApp($s['token'], 'POST', '/events', ['categoryId' => 'wedding'])->json('data');
    $v = fn (array $e) => ['If-Unmodified-Since-Version' => (string) $e['version']];

    eventsApp($s['token'], 'PUT', "/events/{$draft['id']}", ['name' => 'x'], ['If-Unmodified-Since-Version' => 'abc'])->assertStatus(400);
    $one = eventsApp($s['token'], 'PUT', "/events/{$draft['id']}", [
        'name' => 'Wedding', 'serviceCategoryIds' => ['catering', 'decoration'], 'serviceAnswers' => ['catering' => ['guests' => 100]],
        'venueKind' => 'needSuggestions', 'wizardStep' => 3, 'status' => 'completed', 'reference' => 'EVT-HACK',
    ], $v($draft))->assertOk()
        ->assertJsonPath('data.serviceCategoryIds', ['catering', 'decoration'])
        ->assertJsonPath('data.serviceAnswers.catering.guests', 100)
        ->assertJsonPath('data.venueKind', 'need_suggestions')
        ->assertJsonPath('data.wizardStep', 3)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.reference', null)
        ->json('data');

    eventsApp($s['token'], 'PUT', "/events/{$draft['id']}", ['name' => 'stale'], $v($draft))->assertStatus(409);

    // Absent keys stay; removed services are deleted.
    $two = eventsApp($s['token'], 'PATCH', "/events/{$draft['id']}", ['serviceCategoryIds' => ['decoration']], $v($one))->assertOk()
        ->assertJsonPath('data.name', 'Wedding')
        ->assertJsonPath('data.serviceCategoryIds', ['decoration'])
        ->json('data');
    expect(ServiceRequest::query()->where('event_id', $draft['id'])->count())->toBe(1);

    eventsApp($s['token'], 'PATCH', "/events/{$draft['id']}", ['serviceCategoryIds' => ['nope'], 'guestCount' => 'many', 'alternativeDates' => array_fill(0, 11, eventsDate())], $v($two))
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['serviceCategoryIds', 'guestCount', 'alternativeDates']]);
});

it('validates submission with the mobile messages, first error as the message', function () {
    $s = customerSignIn('9876500031');
    $draft = eventsApp($s['token'], 'POST', '/events', [])->json('data');

    eventsAppSubmit($s['token'], $draft['id'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Choose an event type.')
        ->assertJsonPath('errors.name.0', 'Give your event a name.')
        ->assertJsonPath('errors.date.0', 'Choose a date, or mark it as not decided.')
        ->assertJsonPath('errors.location.0', 'Enter a city or area, or mark it as not decided.')
        ->assertJsonPath('errors.services.0', 'Choose at least one service, describe what you need, or ask us to help you choose.');

    $filled = eventsAppDraft($s['token'], [
        'categoryId' => 'other', 'date' => '2020-01-01', 'startTime' => '20:00', 'endTime' => '19:00',
        'budget' => ['mode' => 'range', 'rangeMin' => 100, 'rangeMax' => null],
        'serviceAnswers' => ['catering' => ['guests' => 10]],
    ]);
    $errors = eventsAppSubmit($s['token'], $filled['id'])->assertStatus(422)->assertJsonPath('message', 'Tell us what kind of event it is.')->json('errors');
    expect($errors)->toMatchArray([
        'date' => ['The event date cannot be in the past.'],
        'endTime' => ['End time must be after the start time.'],
        'budget' => ['Choose a budget range.'],
        'catering.mealType' => ['Meals required is required.'],
    ]);
});

it('submits once, filters answers to the published form and refuses later edits', function () {
    $s = customerSignIn('9876500041');
    $e = eventsAppDraft($s['token'], ['serviceAnswers' => ['catering' => [...eventsCateringAnswers(), 'unknownField' => 'x']], 'categoryAnswers' => ['tradition' => 'Hindu', 'junk' => 1]]);

    $data = eventsAppSubmit($s['token'], $e['id'])->assertOk()->json('data');
    $sr = ServiceRequest::query()->where('event_id', $e['id'])->sole();
    expect($sr->answers)->not->toHaveKey('unknownField')
        ->and($sr->schema_version)->toBe(1)
        ->and(RequirementRevision::query()->where('service_request_id', $sr->id)->sole()->changed_by_type)->toBe('customer')
        ->and($data['event']['categoryAnswers'])->toBe(['tradition' => 'Hindu']);

    $event = Event::query()->findOrFail($e['id']);
    expect($event->status_internal)->toBe(EventStatus::Unassigned)
        ->and($event->category_schema_version)->toBe(1)
        ->and(AuditLog::query()->where('action', 'event.submitted')->sole()->after)->toEqual(['reference' => $event->reference, 'services' => 1]);

    eventsAppSubmit($s['token'], $e['id'])->assertStatus(409)->assertJsonPath('message', 'This event has already been submitted.');
    eventsApp($s['token'], 'PATCH', "/events/{$e['id']}", ['name' => 'x'], ['If-Unmodified-Since-Version' => (string) $data['event']['version']])
        ->assertStatus(409)->assertJsonPath('message', 'This event has already been submitted.');
    eventsApp($s['token'], 'DELETE', "/events/{$e['id']}")->assertStatus(409)->assertJsonPath('message', 'Only drafts can be deleted.');

    eventsApp($s['token'], 'GET', "/events/{$e['id']}/service-requests")->assertOk()
        ->assertJsonPath('data.0.status', 'pending_review')
        ->assertJsonPath('data.0.acceptedQuotationId', null);
});

it('sends partner previews to eligible partners without customer details', function () {
    $partner = partnersMake(['city' => 'Thrissur', 'verification_status' => 'verified', 'account_status' => 'active'], ['catering']);
    $user = partnersUserFor($partner);
    $s = customerSignIn('9876500051');
    $e = eventsAppDraft($s['token']);

    eventsAppSubmit($s['token'], $e['id'])->assertOk();

    $rows = eventsOutbox('quotation_request');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->recipient_id)->toBe($user->id)
        ->and($rows[0]->title)->toBe('New Catering enquiry in Thrissur')
        ->and($rows[0]->body)->toBe('Wedding on '.$e['date'].' · 300 guests. CatApp will send details if you are shortlisted.')
        ->and($rows[0]->link)->toBeNull();
});

it('deletes drafts', function () {
    $s = customerSignIn('9876500061');
    $e = eventsAppDraft($s['token']);

    eventsApp($s['token'], 'DELETE', "/events/{$e['id']}")->assertNoContent();
    expect(Event::query()->count())->toBe(0)
        ->and(ServiceRequest::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'event.draft_deleted')->count())->toBe(1);
});

it('attaches own event files, serves them to the owner and removes them', function () {
    catalogFakeStorage();
    $s = customerSignIn('9876500071');
    $e = eventsAppDraft($s['token']);
    $file = eventsAppUpload($s['token']);
    expect(Attachment::query()->findOrFail($file)->purpose)->toBe('event_reference');

    eventsApp($s['token'], 'POST', "/events/{$e['id']}/attachments", ['attachmentIds' => [$file]])->assertOk()
        ->assertJsonPath('data.attachments.0.id', $file)
        ->assertJsonPath('data.attachments.0.url', "/api/v1/app/files/{$file}");

    $other = customerSignIn('9876500072');
    $foreign = eventsAppUpload($other['token']);
    eventsApp($s['token'], 'POST', "/events/{$e['id']}/attachments", ['attachmentIds' => [$foreign]])
        ->assertStatus(422)->assertJsonPath('message', 'One of the files could not be found.');

    // Staff-added customer-visible files on the customer's event can be read by the customer.
    $submitted = eventsAppSubmit($s['token'], $e['id'])->assertOk()->json('data.event');
    $ops = staffUser(['operations_manager']);
    $staffFile = catalogUploadImage($ops, 'event_document', 'customer');
    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/events/{$submitted['id']}/attachments", ['id' => $staffFile->id])->assertNoContent();
    $internal = catalogUploadImage($ops, 'event_document', 'internal');
    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/events/{$submitted['id']}/attachments", ['id' => $internal->id])->assertNoContent();
    forgetGuards();

    $view = eventsApp($s['token'], 'GET', "/events/{$e['id']}")->assertOk()->json('data');
    expect(collect($view['attachments'])->pluck('id')->all())->toBe([$file, $staffFile->id]);
    forgetGuards();
    $this->withToken($s['token'])->get("/api/v1/app/files/{$staffFile->id}")->assertRedirect();
    forgetGuards();
    $this->withToken($s['token'])->getJson("/api/v1/app/files/{$internal->id}")->assertNotFound();
    forgetGuards();
    $this->withToken($other['token'])->getJson("/api/v1/app/files/{$staffFile->id}")->assertNotFound();

    // Customers remove only their own links.
    eventsApp($s['token'], 'DELETE', "/events/{$e['id']}/attachments/{$staffFile->id}")->assertNotFound();
    eventsApp($s['token'], 'DELETE', "/events/{$e['id']}/attachments/{$file}")->assertOk()->assertJsonCount(1, 'data.attachments');
    $titles = collect(eventsApp($s['token'], 'GET', "/events/{$e['id']}/activity")->json('data'))->pluck('title')->all();
    // Two staff files were added; only the customer-visible one shows in the app activity.
    expect(array_count_values($titles)['Document added: '.$internal->original_name] ?? 0)->toBe(1);
});

it('shares alternative dates and notifies the executive', function () {
    $s = customerSignIn('9876500081');
    $e = eventsAppDraft($s['token']);
    eventsAppSubmit($s['token'], $e['id'])->assertOk();
    $exec = staffUser(['customer_care']);
    $this->actingAs(staffUser(['operations_manager']), 'staff')
        ->postJson('/api/v1/admin/events/assign', ['eventIds' => [$e['id']], 'executiveId' => $exec->id])->assertNoContent();
    forgetGuards();

    eventsApp($s['token'], 'POST', "/events/{$e['id']}/alternative-dates", ['dates' => []])->assertStatus(422);
    eventsApp($s['token'], 'POST', "/events/{$e['id']}/alternative-dates", ['dates' => ['2020-01-01']])->assertStatus(422);
    $d1 = eventsDate(60);
    $d2 = eventsDate(61);
    eventsApp($s['token'], 'POST', "/events/{$e['id']}/alternative-dates", ['dates' => [$d2, $d1], 'note' => 'Evenings only'])->assertNoContent();

    eventsApp($s['token'], 'GET', "/events/{$e['id']}")->assertOk()
        ->assertJsonPath('data.alternativeDates', [$d1, $d2])
        ->assertJsonPath('data.dateFlexible', true);
    expect(collect(eventsOutbox('event_alternative_dates'))->pluck('recipient_id')->all())->toBe([$exec->id])
        ->and(AuditLog::query()->where('action', 'event.alternative_dates_shared')->count())->toBe(1);
});

it('cancels at the customer request and notifies staff', function () {
    $manager = staffUser(['operations_manager']);
    $s = customerSignIn('9876500091');
    $draft = eventsAppDraft($s['token']);
    eventsApp($s['token'], 'POST', "/events/{$draft['id']}/cancellation-request", ['reason' => 'x'])->assertStatus(409);
    eventsAppSubmit($s['token'], $draft['id'])->assertOk();

    eventsApp($s['token'], 'POST', "/events/{$draft['id']}/cancellation-request", ['reason' => ' '])
        ->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    eventsApp($s['token'], 'POST', "/events/{$draft['id']}/cancellation-request", ['reason' => 'Plans changed'])->assertNoContent();

    eventsApp($s['token'], 'GET', "/events/{$draft['id']}")->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.statusMessage', 'Cancelled at your request.');
    $event = Event::query()->findOrFail($draft['id']);
    expect($event->cancelled_by)->toBe('customer')
        ->and(collect(eventsOutbox('event_cancellation_requested'))->pluck('recipient_id')->all())->toBe([$manager->id])
        ->and(eventsOutbox('supportUpdate'))->toHaveCount(1)
        ->and(AuditLog::query()->where('action', 'event.cancelled')->sole()->actor_type)->toBe('customer');

    eventsApp($s['token'], 'POST', "/events/{$draft['id']}/cancellation-request", ['reason' => 'Again'])
        ->assertStatus(409)->assertJsonPath('message', 'This event can no longer be cancelled.');
    $activity = eventsApp($s['token'], 'GET', "/events/{$draft['id']}/activity")->json('data');
    expect($activity[0])->toMatchArray(['title' => 'Event cancelled', 'detail' => 'Plans changed', 'actor' => 'You']);
});
