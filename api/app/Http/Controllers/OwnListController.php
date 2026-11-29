<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Finance\RecordController;
use App\Modules\Finance\Support\RecordWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** The complete list of the user's live records, plus delete. */
abstract class OwnListController extends RecordController
{
    /** @return array{0: string, 1: list<array{0: string, 1: string}>} table and ordering */
    abstract protected function listing(): array;

    public function __construct(RecordWriter $writer)
    {
        parent::__construct($writer);
    }

    public function index(Request $request): JsonResponse
    {
        [$table, $order] = $this->listing();
        $query = DB::table($table)->where('user_id', $request->user()->id)->whereNull('deleted_at');

        foreach ($order as [$column, $direction]) {
            $query->orderBy($column, $direction);
        }

        return response()->json(['data' => $query->orderBy('id')->get()->map($this->writer->toArray(...))->all()]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }
}
