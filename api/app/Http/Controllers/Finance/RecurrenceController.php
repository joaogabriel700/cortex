<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Recurrences\RecurrenceWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RecurrenceController extends RecordController
{
    public function __construct(RecurrenceWriter $writer)
    {
        parent::__construct($writer);
    }

    public function index(Request $request): JsonResponse
    {
        $activeOn = $request->query('active_on');

        if ($activeOn !== null && Values::date()($activeOn) !== null) {
            throw Fields::failure([['active_on', 'date']]);
        }

        $rows = DB::table('recurrences')->where('user_id', $request->user()->id)->whereNull('deleted_at')
            ->when($activeOn !== null, fn ($query) => $query->where('start_date', '<=', $activeOn)
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $activeOn)))
            ->orderBy('start_date')->orderBy('id')->get();

        return response()->json(['data' => $rows->map($this->writer->toArray(...))->all()]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $row = $this->writer->find($request->user()->id, $id) ?? throw new ProblemException('not_found', 404);

        return $this->record($row);
    }
}
