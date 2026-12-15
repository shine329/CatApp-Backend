<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/**
 * Everything needed to derive the status of one event (console
 * `EventGraph`). Plain data so the derivation is a pure function with golden
 * tests (design § 12).
 *
 * In M1 invitations, quotations, proposals and bookings do not exist yet;
 * `EventGraphs` passes empty lists. The shapes are fixed now so M2/M3 only
 * fill them in.
 *
 * @phpstan-type EventFacts array{isDraft: bool, cancelled: bool, closed: bool, assignedExecutiveId: string|null, clarificationOpen: bool, verified: bool, date: string|null}
 * @phpstan-type ServiceRequestFacts array{id: string, cancelled: bool, clarificationOpen: bool}
 * @phpstan-type InvitationFacts array{serviceRequestId: string, status: string, deadline: string|null}
 * @phpstan-type QuotationFacts array{serviceRequestId: string, status: string, hasVersions: bool}
 * @phpstan-type ProposalFacts array{status: string, reference: string, publishedServiceRequestIds: list<string>}
 * @phpstan-type BookingFacts array{serviceRequestId: string, status: string}
 */
final class EventGraph
{
    /**
     * @param  EventFacts  $event
     * @param  list<ServiceRequestFacts>  $serviceRequests
     * @param  list<InvitationFacts>  $invitations
     * @param  list<QuotationFacts>  $quotations
     * @param  list<ProposalFacts>  $proposals  `publishedServiceRequestIds` = SRs with a line in the published version
     * @param  list<BookingFacts>  $bookings
     */
    public function __construct(
        public readonly array $event,
        public readonly array $serviceRequests,
        public readonly array $invitations = [],
        public readonly array $quotations = [],
        public readonly array $proposals = [],
        public readonly array $bookings = [],
    ) {}

    /** @return list<ServiceRequestFacts> */
    public function activeServiceRequests(): array
    {
        return array_values(array_filter($this->serviceRequests, fn (array $s): bool => ! $s['cancelled']));
    }
}
