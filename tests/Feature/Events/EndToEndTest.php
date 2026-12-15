<?php

declare(strict_types=1);

use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Task;
use Illuminate\Support\Str;

/*
 * The M1 outcome (spec Â§ 6.6 "Submit"): a customer signs in with OTP, builds
 * a draft in the app, saves it with the version header, submits it with an
 * Idempotency-Key; operations sees it in the console list, opens the
 * workspace, verifies the requirements and assigns an executive; the
 * customer then sees the updated customer-facing status.
 */
beforeEach(fn () => eventsSeed());

it('runs the app-to-console event flow end to end', function () {
    // 1. Customer signs in with OTP.
    $session = customerSignIn('9876500001');
    $token = $session['token'];

    // 2. Creates a draft in the app.
    $draft = eventsApp($token, 'POST', '/events', ['categoryId' => 'wedding'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.reference', null)
        ->assertJsonPath('data.myRole', 'owner')
        ->json('data');

    // 3. Saves it: the version header is required.
    eventsApp($token, 'PATCH', "/events/{$draft['id']}", ['name' => 'Our wedding'])->assertStatus(428);
    $saved = eventsApp($token, 'PATCH', "/events/{$draft['id']}", [
        'name' => 'Our wedding',
        'date' => eventsDate(45),
        'guestCount' => 300,
        'location' => 'Thrissur',
        'categoryAnswers' => ['tradition' => 'Hindu'],
        'serviceCategoryIds' => ['catering'],
        'serviceAnswers' => ['catering' => eventsCateringAnswers()],
    ], ['If-Unmodified-Since-Version' => (string) $draft['version']])
        ->assertOk()
        ->assertJsonPath('data.version', $draft['version'] + 1)
        ->assertJsonPath('data.serviceCategoryIds', ['catering'])
        ->json('data');

    // Staff do not see customer drafts (decision 1).
    $ops = staffUser(['operations_manager']);
    $this->actingAs($ops, 'staff')->getJson('/api/v1/admin/events')->assertOk()->assertJsonCount(0, 'data');
    forgetGuards();

    // 4. Submits with an Idempotency-Key (required).
    eventsApp($token, 'POST', "/events/{$saved['id']}/submit")->assertStatus(400);
    $key = (string) Str::uuid();
    $submitted = eventsAppSubmit($token, $saved['id'], $key)
        ->assertOk()
        ->assertJsonPath('data.event.status', 'submitted')
        ->assertJsonPath('data.event.statusMessage', 'Our team is reviewing your requirements.')
        ->assertJsonPath('data.serviceRequests.0.status', 'pending_review')
        ->json('data');
    $reference = $submitted['event']['reference'];
    expect($reference)->toMatch('/^EVT-\d{4}-\d{4}$/')
        ->and($submitted['serviceRequests'])->toHaveCount(1);

    // A replay returns the stored response; nothing is submitted twice.
    eventsAppSubmit($token, $saved['id'], $key)
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.event.reference', $reference);
    expect(Event::query()->count())->toBe(1);

    // 5. Operations (events.view.all) sees it as an unassigned mobile-app request.
    $rows = $this->actingAs($ops, 'staff')->getJson('/api/v1/admin/events?scope=requests')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->json('data');
    expect($rows[0])->toMatchArray([
        'id' => $saved['id'],
        'reference' => $reference,
        'status' => 'unassigned',
        'leadSource' => 'mobile_app',
        'categoryName' => 'Wedding',
        'budgetLabel' => 'Not decided',
    ])->and($rows[0]['services'][0]['serviceCategoryId'])->toBe('catering');
    expect(eventsOutbox('event_request'))->not->toBeEmpty()
        ->and(Task::query()->where('auto_key', "assign:{$saved['id']}")->value('status'))->toBe(TaskStatus::Open);

    // 6. Opens the workspace.
    $workspace = $this->getJson("/api/v1/admin/events/{$saved['id']}")
        ->assertOk()
        ->assertJsonPath('data.status', 'unassigned')
        ->assertJsonPath('data.event.reference', $reference)
        ->assertJsonPath('data.serviceRequests.0.reference', "{$reference}-S1")
        ->assertJsonPath('data.permissions.assign', true)
        ->json('data');
    expect(collect($workspace['activity'])->pluck('title'))->toContain('Event request submitted');

    // 7. Verifies the requirements.
    $this->postJson("/api/v1/admin/events/{$saved['id']}/verify-requirements")->assertNoContent();

    // 8. Assigns an executive.
    $exec = staffUser(['customer_care']);
    $this->postJson('/api/v1/admin/events/assign', ['eventIds' => [$saved['id']], 'executiveId' => $exec->id])->assertNoContent();
    $this->getJson("/api/v1/admin/events/{$saved['id']}")
        ->assertOk()
        ->assertJsonPath('data.status', 'underReview')
        ->assertJsonPath('data.executive.id', $exec->id);
    expect(Task::query()->where('auto_key', "assign:{$saved['id']}")->value('status'))->toBe(TaskStatus::Done);
    forgetGuards();

    // The executive now sees it through events.view.assigned.
    $this->actingAs($exec, 'staff')->getJson('/api/v1/admin/events')->assertOk()->assertJsonPath('meta.total', 1);
    forgetGuards();

    // 9. The customer sees the updated customer-facing status.
    eventsApp($token, 'GET', "/events/{$saved['id']}")
        ->assertOk()
        ->assertJsonPath('data.status', 'under_review')
        ->assertJsonPath('data.reference', $reference)
        ->assertJsonMissingPath('data.priority')
        ->assertJsonMissingPath('data.assignedExecutiveId');
    $summary = eventsApp($token, 'GET', '/events')->assertOk()->json('data.0');
    expect($summary['event']['status'])->toBe('under_review')
        ->and($summary['pendingActions'])->toBe([]);
    $activity = eventsApp($token, 'GET', "/events/{$saved['id']}/activity")->assertOk()->json('data');
    expect(collect($activity)->pluck('title')->all())->toContain('Requirements verified with the customer', 'Event request submitted')
        ->and(collect($activity)->pluck('title')->all())->not->toContain("Assigned to {$exec->name}")
        ->and(collect($activity)->firstWhere('title', 'Event request submitted')['actor'])->toBe('You');
});
