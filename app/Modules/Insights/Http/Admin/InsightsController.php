<?php

declare(strict_types=1);

namespace App\Modules\Insights\Http\Admin;

use App\Modules\Bookings\Http\Admin\BookingController;
use App\Modules\Insights\Queries\Dashboard;
use App\Modules\Insights\Queries\Reports;
use App\Modules\Insights\Support\InsightFilters;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff dashboard and reports, `/api/v1/admin` (M5). */
final class InsightsController
{
    /** `GET /admin/dashboard` → console `DashboardData`. */
    public function dashboard(Request $request, Dashboard $dashboard): JsonResponse
    {
        return ApiResponse::data($dashboard(BookingController::viewer($request), InsightFilters::from($request)));
    }

    /** `GET /admin/reports/{kind}` → console `ReportData`. */
    public function report(Request $request, string $kind, Reports $reports): JsonResponse
    {
        return ApiResponse::data($reports(BookingController::viewer($request), $kind, InsightFilters::from($request)));
    }
}
