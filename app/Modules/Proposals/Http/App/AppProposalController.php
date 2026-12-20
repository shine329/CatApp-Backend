<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Http\App;

use App\Modules\Bookings\Http\App\AppBookingPresenter;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Proposals\Actions\DecisionInput;
use App\Modules\Proposals\Actions\ExpireProposal;
use App\Modules\Proposals\Actions\RecordCustomerDecision;
use App\Modules\Proposals\Domain\DecisionKind;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Http\Admin\ProposalController;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Shared\Http\Middleware\EnsureIdempotency;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Customer offers, `/api/v1/app` (M2 spec § 4.7). Owner-only; proposals never
 * published, withdrawn, or of another customer's event → 404
 * "Proposal not found.". The app reads only the stored customer snapshot.
 */
final class AppProposalController
{
    public const APP_KINDS = ['accept', 'partial', 'decline', 'clarify', 'modify'];

    public function __construct(private readonly AppEventAccess $access) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $event = $this->access->findOrFail($this->account($request), $id);
        $proposals = Proposal::query()
            ->where('event_id', $event->id)
            ->whereNotNull('published_version')
            ->where('status', '<>', ProposalStatus::Withdrawn->value)
            ->get();
        if ($proposals->isEmpty()) {
            return ApiResponse::data([]);
        }
        $rows = ProposalVersion::query()->whereIn('proposal_id', $proposals->modelKeys())->get()
            ->groupBy('proposal_id');
        $decisions = CustomerDecision::query()->whereIn('proposal_id', $proposals->modelKeys())
            ->orderBy('created_at')->orderBy('id')->get()->groupBy('proposal_id');

        $out = [];
        foreach ($proposals as $p) {
            /** @var ProposalVersion|null $row */
            $row = $rows->get($p->id)?->firstWhere('version', $p->published_version);
            if ($row !== null) {
                $out[] = [$row->published_at->getTimestamp(), AppProposalPresenter::proposal($p, $row, $decisions->get($p->id, collect()))];
            }
        }
        usort($out, fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return ApiResponse::data(array_map(fn (array $x): array => $x[1], $out));
    }

    public function show(Request $request, string $id, ExpireProposal $expire, RecordCustomerDecision $record): JsonResponse
    {
        $account = $this->account($request);
        [$p, $customer] = $this->find($account, $id);

        // Expire-on-read, then one `viewed` decision on the first open (decision 10).
        $expire->ifDue($p->id);
        $p->refresh();
        $open = Event::query()->whereKey($p->event_id)->whereNull('cancelled_at')->whereNull('closed_at')->exists();
        if ($p->status === ProposalStatus::Published && $open) {
            $record($p->id, DecisionInput::app(DecisionKind::Viewed, null, [], [], null, $account, $customer, null));
            $p->refresh();
        }

        return ApiResponse::data($this->present($p));
    }

    public function decide(Request $request, string $id, RecordCustomerDecision $record): JsonResponse
    {
        $account = $this->account($request);
        [$p, $customer] = $this->find($account, $id);

        $rawKind = $request->input('kind');
        if (! is_string($rawKind) || ! in_array($rawKind, self::APP_KINDS, true)) {
            throw Errors::app(['kind' => 'Choose accept, partial, decline, clarify or modify.']);
        }
        $kind = DecisionKind::fromAppKind($rawKind) ?? throw Errors::app(['kind' => 'Choose accept, partial, decline, clarify or modify.']);
        $message = $request->input('message');
        if ($message !== null && ! is_string($message)) {
            throw Errors::app(['message' => 'Send the message as text.']);
        }
        if (is_string($message) && mb_strlen($message) > 2000) {
            throw Errors::app(['message' => 'Use at most 2000 characters.']);
        }
        $lineIds = ProposalController::ids($request->input('lineIds'), 'lineIds');
        $optionalIds = ProposalController::ids($request->input('optionalIds'), 'optionalIds');
        if ($rawKind === 'partial' && $lineIds === []) {
            throw Errors::app(['lineIds' => 'Choose at least one service.']);
        }
        $packageId = $request->input('packageId');

        $decision = $record($p->id, DecisionInput::app(
            $kind,
            is_string($packageId) ? $packageId : null,
            $lineIds,
            $kind->isAcceptance() ? $optionalIds : [],
            $message,
            $account,
            $customer,
            $request->headers->get(EnsureIdempotency::HEADER),
        ));
        $p->refresh();

        // M3: an acceptance creates one booking per accepted line (same transaction); additive.
        $bookings = $decision->kind->isAcceptance()
            ? Booking::query()->where('decision_id', $decision->id)->orderBy('reference')->get()
            : [];

        return ApiResponse::data([
            'proposal' => $this->present($p),
            'decision' => AppProposalPresenter::decision($decision),
            'bookings' => AppBookingPresenter::bookings($bookings),
        ]);
    }

    /** @return array{0: Proposal, 1: Customer} */
    private function find(CustomerAccount $account, string $id): array
    {
        $customer = $this->access->customer($account);
        $p = $customer === null || strlen($id) !== 26 ? null : Proposal::query()->whereKey(strtolower($id))->first();
        if ($p === null || $p->published_version === null || $p->status === ProposalStatus::Withdrawn
            || ! Event::query()->whereKey($p->event_id)->where('customer_id', $customer->id)->exists()) {
            throw new HttpException(404, Proposal::NOT_FOUND);
        }

        /** @var Customer $customer */
        return [$p, $customer];
    }

    /** @return array<string, mixed> */
    private function present(Proposal $p): array
    {
        $row = $p->publishedVersion() ?? throw new HttpException(404, Proposal::NOT_FOUND);

        return AppProposalPresenter::proposal($p, $row);
    }

    private function account(Request $request): CustomerAccount
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return $account;
    }
}
