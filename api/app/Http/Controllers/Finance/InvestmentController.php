<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Investments\BalanceCheckWriter;
use App\Modules\Finance\Investments\Performance;
use App\Modules\Finance\Investments\ProductWriter;
use App\Modules\Finance\Investments\RateWriter;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InvestmentController extends RecordController
{
    public function __construct(ProductWriter $writer, private readonly Performance $performance)
    {
        parent::__construct($writer);
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $today = OccurrenceGenerator::today($userId);
        $rows = $this->listQuery($request, 'investment_products', 'name')->get();

        return response()->json(['data' => $rows->map(fn (object $row) => $this->writer->toArray($row)
            + $this->performance->at($userId, $row->id, $today))->all()]);
    }

    /** The product with its numbers, rates, balance checks and the yield between them. */
    public function show(Request $request, RateWriter $rates, BalanceCheckWriter $checks, string $id): JsonResponse
    {
        $userId = $request->user()->id;
        $row = $this->writer->find($userId, $id) ?? throw new ProblemException('not_found', 404);
        $of = fn (string $table, string $order) => DB::table($table)->where('user_id', $userId)->where('product_id', $row->id)
            ->whereNull('deleted_at')->orderByDesc($order)->get();

        return response()->json(['data' => $this->writer->toArray($row)
            + $this->performance->at($userId, $row->id, OccurrenceGenerator::today($userId))
            + [
                'rates' => $of('investment_rates', 'effective_from')->map($rates->toArray(...))->all(),
                'checks' => $of('investment_balance_checks', 'checked_on')->map($checks->toArray(...))->all(),
                'yields' => $this->performance->yields($userId, $row->id),
            ]], 200, ['ETag' => $this->writer->etag($row)]);
    }
}
