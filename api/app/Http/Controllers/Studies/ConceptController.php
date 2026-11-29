<?php

namespace App\Http\Controllers\Studies;

use App\Http\Controllers\Finance\RecordController;
use App\Modules\Studies\ConceptWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ConceptController extends RecordController
{
    public function __construct(private readonly ConceptWriter $concepts)
    {
        parent::__construct($concepts);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('concepts')->where('user_id', $request->user()->id)->whereNull('deleted_at')
            ->orderBy('title')->orderBy('id')->get();

        return response()->json(['data' => $rows->map($this->writer->toArray(...))->all()]);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        return $this->record($this->concepts->review($request->user()->id, $id, $request->json()->all()));
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }
}
