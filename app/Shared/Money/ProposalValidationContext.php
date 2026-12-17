<?php

declare(strict_types=1);

namespace App\Shared\Money;

/**
 * Inputs of `ProposalCalculator::validate()` / `fullValidate()` (console
 * `ProposalValidationContext` plus what the mock's `fullValidation` reads).
 *
 * Per quotation id:
 *   - status, approvedVersion (null when none), validUntil (of the APPROVED
 *     version's content), serviceRequestCancelled  → `validate()`;
 *   - reference, versionValidUntil (validUntil per version number),
 *     activePricing {quotationVersion, customerPrice} (null when none),
 *     pendingOverride (a pricing decision is `pending_approval`) → `fullValidate()`.
 *
 * @phpstan-type QuotationFacts array{status: string, approvedVersion?: int|null, validUntil?: string|null, serviceRequestCancelled?: bool, reference?: string, versionValidUntil?: array<int, string>, activePricing?: array{quotationVersion: int, customerPrice: int}|null, pendingOverride?: bool}
 */
final class ProposalValidationContext
{
    /**
     * @param  string  $today  IST `yyyy-MM-dd`
     * @param  array<string, QuotationFacts>  $quotations
     */
    public function __construct(
        public readonly string $today,
        public readonly array $quotations,
    ) {}
}
