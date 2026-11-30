<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Cards\InvoiceDatesWriter;
use App\Modules\Finance\Cards\Invoices;
use App\Modules\Finance\Ledger\TransactionWriter;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CardInvoiceController extends Controller
{
    /** Replaces the two dates of one invoice. */
    public function update(Request $request, InvoiceDatesWriter $writer, string $id): JsonResponse
    {
        $row = $writer->update($request->user()->id, $id, $request->headers->get('If-Match'), $request->json()->all());

        return response()->json(['data' => $writer->toArray($row)], 200, ['ETag' => $writer->etag($row)]);
    }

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
