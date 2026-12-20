<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Http\Admin;

use App\Modules\Bookings\Models\Booking;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Actions\CreateProposal;
use App\Modules\Proposals\Actions\DecideApproval;
use App\Modules\Proposals\Actions\DecisionInput;
use App\Modules\Proposals\Actions\PublishProposal;
use App\Modules\Proposals\Actions\RecordCustomerDecision;
use App\Modules\Proposals\Actions\ReviseProposal;
use App\Modules\Proposals\Actions\SaveInternalNotes;
use App\Modules\Proposals\Actions\SaveProposalDraft;
use App\Modules\Proposals\Actions\SubmitForApproval;
use App\Modules\Proposals\Actions\WithdrawProposal;
use App\Modules\Proposals\Domain\DecisionChannel;
use App\Modules\Proposals\Domain\DecisionKind;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Proposals\Queries\ProposalList;
use App\Modules\Proposals\Support\ProposalAccess;
use App\Modules\Proposals\Support\ProposalFacts;
use App\Shared\Http\Middleware\EnsureIdempotency;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use App\Shared\Money\ProposalCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Staff proposal endpoints, `/api/v1/admin/proposals` (M2 spec § 4.5, § 4.6). */
final class ProposalController
{
    public function __construct(private readonly ProposalAccess $access) {}

    public function index(Request $request, ProposalList $list): JsonResponse
    {
        [$page, $rows] = $list->paginate(ListQuery::from($request), $this->viewer($request));

        return new JsonResponse(['data' => $rows, 'meta' => ApiResponse::meta($page)]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $viewer = $this->viewer($request);
        [$p, $event] = $this->access->findOrFail($id, $viewer);
        $seeFinance = $viewer->hasAnyPermission('internal.finance.view');
        $working = in_array($p->status->value, ProposalStatus::workingValues(), true);
        $threshold = (int) config('catapp.sourcing.proposal.approval_threshold');
        $decisions = CustomerDecision::query()->where('proposal_id', $p->id)->orderBy('created_at')->orderBy('id')->get();

        return ApiResponse::data([
            'proposal' => ProposalPresenter::proposal($p, $seeFinance),
            'event' => [
                'id' => $event->id,
                'reference' => $event->reference,
                'name' => $event->name,
                'date' => $event->dateString(),
                'location' => $event->location,
                'guestCount' => $event->guest_count,
                'customerName' => (string) Customer::query()->whereKey($event->customer_id)->value('name'),
                'status' => $event->status_internal->value,
            ],
            'options' => ProposalFacts::builderOptions($event, $seeFinance),
            'decisions' => array_values($decisions->map(fn (CustomerDecision $d): array => ProposalPresenter::decision($d))->all()),
            'validationErrors' => $working ? ProposalFacts::errors($p->draft) : [],
            'needsApproval' => ProposalCalculator::needsApproval($p->draft, $threshold),
            'permissions' => [
                'edit' => $viewer->hasAnyPermission('proposals.create') && $p->status === ProposalStatus::Draft,
                'approve' => $viewer->hasAnyPermission('proposals.approve'),
                'publish' => $viewer->hasAnyPermission('proposals.publish'),
                'seeFinance' => $seeFinance,
                'recordDecision' => $viewer->hasAnyPermission('proposals.publish', 'bookings.confirm'),
            ],
        ]);
    }

    public function options(Request $request, string $eventId, EventVisibility $visibility): JsonResponse
    {
        $viewer = $this->viewer($request);
        $event = $visibility->findOrFail($eventId, $viewer);

        return ApiResponse::data(ProposalFacts::builderOptions($event, $viewer->hasAnyPermission('internal.finance.view')));
    }

    public function store(Request $request, string $eventId, CreateProposal $create): JsonResponse
    {
        $viewer = $this->viewer($request);
        $p = $create($eventId, $viewer);

        return ApiResponse::created(ProposalPresenter::proposal($p, $viewer->hasAnyPermission('internal.finance.view'), []));
    }

    public function saveDraft(Request $request, string $id, SaveProposalDraft $save): JsonResponse
    {
        $viewer = $this->viewer($request);

        return ApiResponse::data(ProposalPresenter::proposal($save($request, $id, $viewer), $viewer->hasAnyPermission('internal.finance.view')));
    }

    public function internalNotes(Request $request, string $id, SaveInternalNotes $save): JsonResponse
    {
        $save($id, $request->input('notes'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function submit(Request $request, string $id, SubmitForApproval $submit): JsonResponse
    {
        $submit($id, $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function approval(Request $request, string $id, DecideApproval $decide): JsonResponse
    {
        $decide($id, $request->input('approve'), $request->input('note'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function publish(Request $request, string $id, PublishProposal $publish): JsonResponse
    {
        $viewer = $this->viewer($request);

        return ApiResponse::data(ProposalPresenter::proposal($publish($id, $viewer), $viewer->hasAnyPermission('internal.finance.view')));
    }

    public function withdraw(Request $request, string $id, WithdrawProposal $withdraw): JsonResponse
    {
        $withdraw($id, $request->input('reason'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function revise(Request $request, string $id, ReviseProposal $revise): JsonResponse
    {
        $viewer = $this->viewer($request);

        return ApiResponse::data(ProposalPresenter::proposal($revise($id, $viewer), $viewer->hasAnyPermission('internal.finance.view')));
    }

    public function customerView(Request $request, string $id): JsonResponse
    {
        [$p, $event] = $this->access->findOrFail($id, $this->viewer($request));
        $requested = $request->query('version');
        if ($requested !== null && $requested !== '') {
            $row = is_string($requested) && ctype_digit($requested)
                ? ProposalVersion::query()->where('proposal_id', $p->id)->where('version', (int) $requested)->first()
                : null;
            if ($row === null) {
                throw new HttpException(404, 'Version not found.');
            }
            $version = $row->content;
        } elseif ($p->published_version !== null && ! in_array($p->status->value, ProposalStatus::workingValues(), true)) {
            $version = $p->publishedVersion()->content ?? $p->draft;
        } else {
            $version = $p->draft;
        }

        return ApiResponse::data([
            'version' => ProposalPresenter::customerView($version),
            'eventName' => $event->name,
            'customerName' => (string) Customer::query()->whereKey($event->customer_id)->value('name'),
            'reference' => $p->reference,
            'status' => $p->status->value,
        ]);
    }

    public function decision(Request $request, string $id, RecordCustomerDecision $record): JsonResponse
    {
        $viewer = $this->viewer($request);
        [$p] = $this->access->findOrFail($id, $viewer);

        $channel = $request->input('channel');
        if ($channel !== DecisionChannel::RecordedByStaff->value) {
            throw Errors::invalid(['channel' => ['Decisions from the app are recorded by the app.']], 'Decisions from the app are recorded by the app.');
        }
        if ($request->boolean('simulated')) {
            throw Errors::invalid(['simulated' => ['Simulation is not available.']], 'Simulation is not available.');
        }
        $detail = $request->input('channelDetail');
        if ($detail !== null && (! is_string($detail) || ! in_array($detail, DecisionChannel::DETAILS, true))) {
            throw Errors::make(422, 'Choose how the customer told you.', ['channelDetail' => ['Invalid']]);
        }
        $kind = is_string($request->input('kind')) ? DecisionKind::tryFrom($request->input('kind')) : null;
        if ($kind === null) {
            throw Errors::invalid(['kind' => ['Choose what the customer decided.']], 'Choose what the customer decided.');
        }
        $message = $request->input('message');
        if ($message !== null && (! is_string($message) || mb_strlen($message) > 2000)) {
            throw Errors::invalid(['message' => ['Use at most 2000 characters']]);
        }
        $packageId = $request->input('packageId');

        $decision = $record($p->id, DecisionInput::staff(
            $kind,
            is_string($packageId) ? $packageId : null,
            self::ids($request->input('lineIds'), 'lineIds'),
            self::ids($request->input('optionalIds'), 'optionalIds'),
            is_string($message) ? $message : null,
            $detail,
            $viewer,
            $request->headers->get(EnsureIdempotency::HEADER),
        ));

        return ApiResponse::data([
            'bookingIds' => Booking::query()->where('decision_id', $decision->id)->orderBy('reference')->pluck('id')->values()->all(),
            'decisionId' => $decision->id,
            'acceptedLineIds' => $decision->accepted_line_ids,
        ]);
    }

    /** @return list<string> */
    public static function ids(mixed $raw, string $field): array
    {
        if ($raw === null) {
            return [];
        }
        if (! is_array($raw) || count($raw) > 100) {
            throw Errors::invalid([$field => ['Send a list of ids.']]);
        }
        $out = [];
        foreach ($raw as $id) {
            if (! is_string($id) || $id === '' || strlen($id) > 129) {
                throw Errors::invalid([$field => ['Send a list of ids.']]);
            }
            $out[] = $id;
        }

        return array_values(array_unique($out));
    }

    private function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
