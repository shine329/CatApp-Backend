<?php

declare(strict_types=1);

namespace App\Shared\Money;

/**
 * Console `CommissionResult`. `source` ∈ booking_override, partner_agreement,
 * service_category, default, none; `model` ∈ percentage, fixed_fee.
 */
final class CommissionResult
{
    public function __construct(
        public readonly int $amount,
        public readonly string $source,
        public readonly string $model,
        public readonly ?int $rateBp = null,
        public readonly ?string $ruleId = null,
    ) {}

    /**
     * QuotationDetail `commissionSource` text: the source with spaces, plus
     * the rate for percentage models, e.g. `service category · 10%`.
     */
    public function label(): string
    {
        $text = str_replace('_', ' ', $this->source);
        if ($this->model === 'percentage' && $this->rateBp !== null) {
            $text .= ' · '.Money::formatPercent($this->rateBp);
        }

        return $text;
    }

    /** @return array{amount: int, ruleId: string|null, source: string, model: string, rateBp: int|null} */
    public function toArray(): array
    {
        return [
            'amount' => $this->amount,
            'ruleId' => $this->ruleId,
            'source' => $this->source,
            'model' => $this->model,
            'rateBp' => $this->rateBp,
        ];
    }
}
