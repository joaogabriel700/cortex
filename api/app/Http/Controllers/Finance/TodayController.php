<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Career\Interviews;
use Carbon\CarbonImmutable;
use App\Modules\Finance\Goals\GoalList;
use App\Modules\Finance\Planning\MonthView;
use App\Modules\Finance\Planning\UpcomingBills;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Tasks\DayView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The "Hoje" panel (decisions 23 and 50): only the blocks with real data. */
class TodayController extends Controller
{
    private const COMING_SOON = ['quick_capture'];

    private const BILL_DAYS = 10;

    public function __invoke(Request $request, MonthView $month, UpcomingBills $bills, DayView $tasks, GoalList $goals): JsonResponse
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
                'interviews' => ['status' => 'ready', 'data' => Interviews::between(
                    $user->id, $today, CarbonImmutable::parse($today, 'UTC')->addDays(14)->toDateString(),
                )],
                'study_reviews' => ['status' => 'ready', 'data' => DB::table('concepts')->where('user_id', $user->id)
                    ->whereNull('deleted_at')->where('review_on', '<=', $today)->orderBy('review_on')->orderBy('title')
                    ->get(['id', 'title', 'level', 'review_on'])->all()],
                // The goal in focus (decision 19): the open one first by priority, then by date.
                'focus_goal' => ['status' => 'ready', 'data' => $goals->of($user->id, openOnly: true, limit: 1)[0] ?? null],
                'tasks_and_habits' => ['status' => 'ready', 'data' => array_intersect_key(
                    $tasks->of($user->id, $today, $today), ['tasks' => 0, 'routines' => 0],
                )],
            ] + array_fill_keys(self::COMING_SOON, ['status' => 'coming_soon']),
        ]]);
    }
}
