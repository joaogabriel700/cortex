<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Accounts\Balances;
use App\Modules\Finance\Goals\GoalWriter;
use App\Modules\Finance\Goals\Progress;
use App\Modules\Finance\Investments\Performance;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class GoalController extends RecordController
{
    public function __construct(GoalWriter $writer)
    {
        parent::__construct($writer);
    }

    /** Open goals by priority, then the bought ones, each with how much is saved today. */
    public function index(Request $request, Balances $balances, Performance $performance, Progress $progress): JsonResponse
    {
        $userId = $request->user()->id;
        $today = OccurrenceGenerator::today($userId);
        $rows = DB::table('goals')->where('user_id', $userId)->whereNull('deleted_at')
            ->orderByRaw('purchased_at IS NOT NULL')->orderBy('priority')->orderByRaw('target_date NULLS LAST')->orderBy('id')->get();
        $byAccount = $rows->contains(fn (object $row) => $row->account_id !== null)
            ? $balances->snapshot($userId, [$today])['balances'] : [];

        return response()->json(['data' => $rows->map(function (object $row) use ($userId, $today, $byAccount, $performance, $progress) {
            $saved = match (true) {
                $row->account_id !== null => max(0, $byAccount[$row->account_id][$today] ?? 0),
                $row->investment_product_id !== null => max(0, $performance->at($userId, $row->investment_product_id, $today)['estimated_value_cents']),
                default => (int) $row->saved_cents,
            };

            return $this->writer->toArray($row) + [
                'target_cents' => $row->unit_price_cents === null ? null : (int) $row->unit_price_cents * (int) $row->quantity,
                'current_cents' => $saved,
                'progress' => $progress->of($row, $saved, $today),
            ];
        })->all()]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }
}
