<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Database\Seeders;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Quotations\Models\CommissionRule;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The console mock's starting commission rules (spec § 8, decision 3):
 * default 12 %, catering 10 %, venue 8 %, photography 15 %, transportation a
 * fixed ₹1,500, effective from the seed date. Insert-if-empty: once any rule
 * exists (or staff changed them) nothing is touched. Category rules whose
 * category is not in the catalogue are skipped.
 */
final class CommissionRuleSeeder extends Seeder
{
    /** @var list<array{scope: string, category: string|null, model: string, rate: int|null, fee: int|null}> */
    private const RULES = [
        ['scope' => 'default', 'category' => null, 'model' => 'percentage', 'rate' => 1200, 'fee' => null],
        ['scope' => 'service_category', 'category' => 'catering', 'model' => 'percentage', 'rate' => 1000, 'fee' => null],
        ['scope' => 'service_category', 'category' => 'venue', 'model' => 'percentage', 'rate' => 800, 'fee' => null],
        ['scope' => 'service_category', 'category' => 'photography', 'model' => 'percentage', 'rate' => 1500, 'fee' => null],
        ['scope' => 'service_category', 'category' => 'transportation', 'model' => 'fixed_fee', 'rate' => null, 'fee' => 150_000],
    ];

    public function run(): void
    {
        if (CommissionRule::query()->exists()) {
            return;
        }

        $today = BusinessDate::today();
        foreach (self::RULES as $r) {
            if ($r['category'] !== null && ! DB::table('service_categories')->where('id', $r['category'])->exists()) {
                continue;
            }
            $rule = new CommissionRule;
            $rule->forceFill([
                'scope' => $r['scope'],
                'service_category_id' => $r['category'],
                'partner_id' => null,
                'model' => $r['model'],
                'rate_bp' => $r['rate'],
                'fixed_fee' => $r['fee'],
                'active' => true,
                'effective_from' => $today,
                'notes' => 'Starting rule',
            ])->save();
        }
    }
}
