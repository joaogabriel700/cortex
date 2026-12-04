<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Goals\GoalList;
use App\Modules\Finance\Goals\GoalWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class GoalController extends RecordController
{
    public function __construct(GoalWriter $writer)
    {
        parent::__construct($writer);
    }

    /** Open goals by priority, then the bought ones, each with how much is saved today. */
    public function index(Request $request, GoalList $goals): JsonResponse
    {
        return response()->json(['data' => $goals->of($request->user()->id)]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }
}
