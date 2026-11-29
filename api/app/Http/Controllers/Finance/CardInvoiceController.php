<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Cards\Invoices;
use App\Modules\Finance\Ledger\TransactionWriter;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CardInvoiceController extends Controller
{
    public function show(Request $request, Invoices $invoices, TransactionWriter $transactions, string $id): JsonResponse
    {
        $userId = $request->user()->id;
        $row = $invoices->detail($userId, OccurrenceGenerator::today($userId), $id)
            ?? throw new ProblemException('not_found', 404);

        return response()->json(['data' => Invoices::summary($row) + [
            'items' => json_decode($row->items ?? '[]'),
            'payments' => array_map($transactions->toArray(...), json_decode($row->payments ?? '[]')),
        ]]);
    }
}
