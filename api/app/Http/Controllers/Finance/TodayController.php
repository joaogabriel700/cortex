<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Planning\MonthView;
use App\Modules\Finance\Planning\UpcomingBills;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The "Hoje" panel (decisions 23 and 50): only the blocks with real data, all from Finance. */
class TodayController extends Controller
{
    private const COMING_SOON = ['focus_goal', 'tasks_and_habits', 'study_reviews', 'interviews', 'quick_capture'];

    private const BILL_DAYS = 10;

    public function __invoke(Request $request, MonthView $month, UpcomingBills $bills): JsonResponse
    {
        $user = $request->user();
        $today = OccurrenceGenerator::today($user->id);
        $currency = $user->default_currency;

        return response()->json(['data' => [
            'today' => $today,
            'currency' => $currency,
            'blocks' => [
                'month_summary' => ['status' => 'ready', 'data' => $month->of($user->id, substr($today, 0, 8).'01', $currency)['totals']],
                'upcoming_bills' => ['status' => 'ready', 'data' => $bills->until($user->id, $today, self::BILL_DAYS)],
            ] + array_fill_keys(self::COMING_SOON, ['status' => 'coming_soon']),
        ]]);
    }
}
