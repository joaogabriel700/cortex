<?php

namespace App\Http\Controllers\Studies;

use App\Http\Controllers\Finance\RecordController;
use App\Modules\Studies\CoursePlanner;
use App\Modules\Studies\CourseWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class CourseController extends RecordController
{
    public function __construct(CourseWriter $writer)
    {
        parent::__construct($writer);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('courses')->where('user_id', $request->user()->id)->whereNull('deleted_at')
            ->orderBy('priority')->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $rows->map($this->writer->toArray(...))->all()]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }

    /** Plans the price of the course in a month (decision 10). */
    public function plan(Request $request, CoursePlanner $planner, string $id): JsonResponse
    {
        [$item, $created] = $planner->plan($request->user()->id, $id, $request->json()->all());

        return response()->json(['data' => $item], $created ? 201 : 200);
    }
}
