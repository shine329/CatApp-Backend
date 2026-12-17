<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Domain\CommissionModel;
use App\Modules\Quotations\Domain\CommissionScope;
use App\Modules\Quotations\Http\Admin\CommissionRuleResource;
use App\Modules\Quotations\Models\CommissionRule;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/commission-rules` and `PUT /admin/commission-rules/{id}`
 * (mock `saveCommissionRule`, spec § 4.4): the console `CommissionRule` plus
 * `reason?`. Messages (mock): "Rate must be between 0% and 50%.", "Enter the
 * fixed fee.", "Choose the service category.", "Choose the partner."; unknown
 * category/partner and a missing date are 422 too (additions). Fields that
 * do not apply to the scope/model are cleared. Audit
 * `commission.rule_created` / `commission.rule_changed` with before/after.
 */
final class SaveCommissionRule
{
    public const RATE = 'Rate must be between 0% and 50%.';

    public const FIXED_FEE = 'Enter the fixed fee.';

    public const CATEGORY = 'Choose the service category.';

    public const PARTNER = 'Choose the partner.';

    /** @param array<string, mixed> $body */
    public function create(array $body, User $actor): CommissionRule
    {
        $values = self::values($body);

        return DB::transaction(function () use ($values, $body, $actor): CommissionRule {
            $rule = new CommissionRule;
            $rule->forceFill($values)->save();
            Audit::record('commission.rule_created', $rule, after: self::snapshot($rule), reason: self::reason($body), actor: $actor, entityLabel: $rule->scope->value);

            return $rule->refresh();
        });
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body, Request $request, User $actor): CommissionRule
    {
        return DB::transaction(function () use ($id, $body, $request, $actor): CommissionRule {
            $rule = CommissionRule::query()->whereKey($id)->lockForUpdate()->first();
            if ($rule === null) {
                throw new HttpException(404, CommissionRule::NOT_FOUND);
            }
            VersionCheck::assert($request, $rule);
            $values = self::values($body);
            $before = self::snapshot($rule);
            $rule->forceFill($values)->save();
            Audit::record('commission.rule_changed', $rule, before: $before, after: self::snapshot($rule), reason: self::reason($body), actor: $actor, entityLabel: $rule->scope->value);

            return $rule->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private static function values(array $b): array
    {
        $errors = [];
        $scope = is_string($b['scope'] ?? null) ? CommissionScope::tryFrom($b['scope']) : null;
        if ($scope === null) {
            $errors['scope'] = 'Choose default, service category or partner.';
        }
        $model = is_string($b['model'] ?? null) ? CommissionModel::tryFrom($b['model']) : null;
        if ($model === null) {
            $errors['model'] = 'Choose percentage or fixed fee.';
        }

        $rate = $b['rateBp'] ?? null;
        $fixed = $b['fixedFee'] ?? null;
        if ($model === CommissionModel::Percentage && (! is_int($rate) || $rate < 0 || $rate > 5000)) {
            $errors['rateBp'] = self::RATE;
        }
        if ($model === CommissionModel::FixedFee && (! is_int($fixed) || $fixed < 0 || $fixed > 1_000_000_000_000)) {
            $errors['fixedFee'] = self::FIXED_FEE;
        }

        $category = is_string($b['serviceCategoryId'] ?? null) && $b['serviceCategoryId'] !== '' ? $b['serviceCategoryId'] : null;
        $partner = is_string($b['partnerId'] ?? null) && $b['partnerId'] !== '' ? $b['partnerId'] : null;
        if ($scope === CommissionScope::ServiceCategory) {
            if ($category === null) {
                $errors['serviceCategoryId'] = self::CATEGORY;
            } elseif (! DB::table('service_categories')->where('id', $category)->exists()) {
                $errors['serviceCategoryId'] = 'Unknown service category.';
            }
        }
        if ($scope === CommissionScope::Partner) {
            if ($partner === null) {
                $errors['partnerId'] = self::PARTNER;
            } elseif (preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}$/', $partner) !== 1 || ! DB::table('service_partners')->where('id', $partner)->exists()) {
                $errors['partnerId'] = 'Unknown partner.';
            }
        }

        $effectiveFrom = $b['effectiveFrom'] ?? null;
        if (! BusinessDate::isIsoDate($effectiveFrom)) {
            $errors['effectiveFrom'] = 'Choose the date the rule takes effect.';
        }
        $notes = $b['notes'] ?? null;
        if ($notes !== null && (! is_string($notes) || mb_strlen($notes) > 500)) {
            $errors['notes'] = 'Notes are limited to 500 characters.';
        }
        $active = $b['active'] ?? true;
        if (! is_bool($active)) {
            $errors['active'] = 'Must be true or false.';
        }

        if ($errors !== []) {
            throw Errors::app($errors);
        }

        return [
            'scope' => $scope,
            'service_category_id' => $scope === CommissionScope::ServiceCategory ? $category : null,
            'partner_id' => $scope === CommissionScope::Partner ? $partner : null,
            'model' => $model,
            'rate_bp' => $model === CommissionModel::Percentage ? $rate : null,
            'fixed_fee' => $model === CommissionModel::FixedFee ? $fixed : null,
            'active' => $active,
            'effective_from' => $effectiveFrom,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
        ];
    }

    /** @param array<string, mixed> $b */
    private static function reason(array $b): ?string
    {
        $r = $b['reason'] ?? null;

        return is_string($r) && trim($r) !== '' ? trim($r) : null;
    }

    /** @return array<string, mixed> */
    private static function snapshot(CommissionRule $rule): array
    {
        return CommissionRuleResource::of($rule);
    }
}
