<?php

declare(strict_types=1);

use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Shared\StateMachine\StateMachine;
use App\Shared\StateMachine\TransitionError;

/*
 * The three M2 machines are exact ports of the console `transitions.ts`
 * (M2 spec § 2, § 10): every listed pair passes, everything else throws a
 * self-rendering 409 with the console message.
 */

/** @return array<string, list<string>> the console tables, verbatim */
function stateMachineTables(): array
{
    return [
        InvitationStatus::class => [
            'sent' => ['viewed', 'accepted', 'declined', 'clarification_requested', 'quoted', 'withdrawn_by_admin', 'expired'],
            'viewed' => ['accepted', 'declined', 'clarification_requested', 'quoted', 'withdrawn_by_admin', 'expired'],
            'clarification_requested' => ['accepted', 'declined', 'viewed', 'quoted', 'withdrawn_by_admin', 'expired'],
            'accepted' => ['quoted', 'declined', 'withdrawn_by_admin', 'expired'],
            'quoted' => ['withdrawn_by_admin'],
            'declined' => [],
            'withdrawn_by_admin' => [],
            'expired' => ['sent'],
        ],
        QuotationStatus::class => [
            'draft' => ['submitted', 'withdrawn'],
            'submitted' => ['under_review', 'revision_requested', 'approved', 'rejected', 'withdrawn', 'expired', 'superseded'],
            'under_review' => ['revision_requested', 'approved', 'rejected', 'withdrawn', 'expired', 'superseded'],
            'revision_requested' => ['submitted', 'withdrawn', 'expired', 'superseded'],
            'approved' => ['submitted', 'revision_requested', 'superseded', 'withdrawn', 'expired'],
            'rejected' => [],
            'withdrawn' => [],
            'superseded' => [],
            'expired' => [],
        ],
        ProposalStatus::class => [
            'draft' => ['pending_approval', 'approved', 'withdrawn'],
            'pending_approval' => ['approved', 'draft', 'withdrawn'],
            'approved' => ['published', 'draft', 'withdrawn'],
            'published' => ['viewed', 'clarification_requested', 'modification_requested', 'accepted', 'partially_accepted', 'declined', 'expired', 'superseded', 'withdrawn'],
            'viewed' => ['clarification_requested', 'modification_requested', 'accepted', 'partially_accepted', 'declined', 'expired', 'superseded', 'withdrawn'],
            'clarification_requested' => ['viewed', 'accepted', 'partially_accepted', 'declined', 'superseded', 'expired', 'withdrawn'],
            'modification_requested' => ['superseded', 'declined', 'expired', 'withdrawn', 'accepted', 'partially_accepted'],
            'partially_accepted' => ['accepted', 'superseded'],
            'accepted' => [],
            'declined' => ['superseded'],
            'expired' => ['superseded'],
            'superseded' => [],
            'withdrawn' => [],
        ],
    ];
}

it('matches the console tables pair by pair', function () {
    foreach (stateMachineTables() as $enum => $table) {
        expect(array_map(fn ($c) => $c->value, $enum::cases()))->toEqualCanonicalizing(array_keys($table));
        foreach ($enum::cases() as $from) {
            expect(array_map(fn ($c) => $c->value, $from->allowedTransitions()))->toBe($table[$from->value]);
            foreach ($enum::cases() as $to) {
                $allowed = in_array($to->value, $table[$from->value], true);
                expect(StateMachine::can($from, $to))->toBe($allowed);
                if ($allowed) {
                    StateMachine::assert('x', $from, $to);
                } else {
                    expect(fn () => StateMachine::assert('x', $from, $to))->toThrow(TransitionError::class);
                }
            }
        }
    }
});

it('refuses from = to and moves across machines', function () {
    expect(StateMachine::can(QuotationStatus::Draft, QuotationStatus::Draft))->toBeFalse()
        ->and(StateMachine::can(InvitationStatus::Expired, InvitationStatus::Expired))->toBeFalse()
        ->and(StateMachine::can(InvitationStatus::Sent, QuotationStatus::Submitted))->toBeFalse();
});

it('renders a 409 with the console message', function () {
    try {
        StateMachine::assert(ProposalStatus::ENTITY, ProposalStatus::PendingApproval, ProposalStatus::Published);
        $this->fail('Expected a TransitionError.');
    } catch (TransitionError $e) {
        expect($e->getStatusCode())->toBe(409)
            ->and($e->getMessage())->toBe('This proposal cannot move from "pending approval" to "published".');
        $response = $e->render();
        expect($response->getStatusCode())->toBe(409)
            ->and($response->getData(true))->toBe(['message' => 'This proposal cannot move from "pending approval" to "published".']);
    }

    expect(fn () => StateMachine::assert(InvitationStatus::ENTITY, InvitationStatus::Declined, InvitationStatus::WithdrawnByAdmin))
        ->toThrow(TransitionError::class, 'This quotation request cannot move from "declined" to "withdrawn by admin".');
    expect(fn () => StateMachine::assert(QuotationStatus::ENTITY, QuotationStatus::Rejected, QuotationStatus::Submitted))
        ->toThrow(TransitionError::class, 'This quotation cannot move from "rejected" to "submitted".');
});

it('exposes the helper status sets', function () {
    expect(ProposalStatus::liveValues())->toBe(['published', 'viewed', 'clarification_requested', 'modification_requested'])
        ->and(QuotationStatus::openValues())->toBe(['submitted', 'under_review'])
        ->and(InvitationStatus::openValues())->toBe(['sent', 'viewed', 'accepted', 'clarification_requested'])
        ->and(InvitationStatus::expirableValues())->toBe(['sent', 'viewed', 'accepted']);
});
